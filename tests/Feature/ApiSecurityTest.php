<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\TokenAbilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Sanctum API security: token generation, request headers, and route protection.
 */
class ApiSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'owner', 'is_active' => true]);
        $this->staff = User::factory()->create(['role' => 'staff', 'is_active' => true]);
    }

    /** A request carrying `Authorization: Bearer <token>`, with the guard cache cleared so
     *  a previous request in the same test cannot leak its authenticated user. */
    private function api(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function login(User $user, array $extra = [])
    {
        return $this->postJson('/api/login', $extra + ['email' => $user->email, 'password' => 'password']);
    }

    private function tokenWith(User $user, array $abilities, string $name = 'test'): string
    {
        return $user->createToken($name, $abilities)->plainTextToken;
    }

    // ============================ 1. Token generation ================================

    public function test_login_returns_a_prefixed_bearer_token_with_abilities_and_expiry(): void
    {
        $response = $this->login($this->staff, ['device_name' => 'phone'])->assertOk();

        $token = $response->json('token');
        $this->assertStringContainsString('|sst_', $token, 'prefix lets secret scanners recognise a leaked token');
        $response->assertJson([
            'token_type' => 'Bearer',
            'abilities' => [TokenAbilities::READ, TokenAbilities::WRITE],
        ]);
        $this->assertEqualsWithDelta(
            now()->addMinutes(10080)->timestamp,
            \Carbon\Carbon::parse($response->json('expires_at'))->timestamp,
            5
        );
    }

    public function test_only_a_hash_of_the_token_is_stored(): void
    {
        $plain = $this->login($this->staff)->json('token');
        [, $secret] = explode('|', $plain, 2);

        $stored = DB::table('personal_access_tokens')->value('token');

        $this->assertNotSame($secret, $stored);
        $this->assertSame(hash('sha256', $secret), $stored);
    }

    public function test_owner_tokens_get_admin_abilities_and_staff_tokens_do_not(): void
    {
        $this->assertEqualsCanonicalizing(
            [TokenAbilities::READ, TokenAbilities::WRITE, TokenAbilities::CATALOG, TokenAbilities::STAFF],
            $this->login($this->owner)->json('abilities')
        );
        $this->assertNotContains(TokenAbilities::CATALOG, $this->login($this->staff)->json('abilities'));
        $this->assertNotContains('*', $this->login($this->owner)->json('abilities'));
    }

    public function test_every_login_failure_looks_identical(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);

        $responses = [
            $this->postJson('/api/login', ['email' => $this->staff->email, 'password' => 'wrong']),
            $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'password']),
            $this->login($inactive),
        ];

        foreach ($responses as $response) {
            $response->assertStatus(401);
            $this->assertSame($responses[0]->json(), $response->json());
        }
    }

    public function test_email_is_matched_case_insensitively(): void
    {
        $this->login($this->staff, ['email' => '  ' . strtoupper($this->staff->email) . ' '])->assertOk();
    }

    public function test_login_input_is_validated(): void
    {
        $this->postJson('/api/login', [])->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
        $this->login($this->staff, ['device_name' => str_repeat('x', 101)])->assertStatus(422)->assertJsonValidationErrors('device_name');
    }

    public function test_login_is_rate_limited_per_account_and_address(): void
    {
        RateLimiter::clear('x');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => $this->staff->email, 'password' => 'wrong'])->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => $this->staff->email, 'password' => 'wrong'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');

        // ...and the correct password is not let through while locked out
        $this->login($this->staff)->assertStatus(429);
    }

    public function test_logging_in_again_from_the_same_device_replaces_its_token(): void
    {
        $this->login($this->staff, ['device_name' => 'phone']);
        $this->login($this->staff, ['device_name' => 'phone']);
        $this->login($this->staff, ['device_name' => 'tablet']);

        $this->assertSame(2, $this->staff->tokens()->count());
    }

    public function test_a_user_cannot_hold_more_than_ten_tokens(): void
    {
        foreach (range(1, 12) as $i) {
            $this->staff->createToken("old-{$i}");
        }

        $this->login($this->staff, ['device_name' => 'new'])->assertOk();

        $this->assertSame(10, $this->staff->tokens()->count());
        $this->assertTrue($this->staff->tokens()->where('name', 'new')->exists());
    }

    public function test_accounts_with_two_factor_enabled_cannot_get_a_token_from_a_password_alone(): void
    {
        $this->staff->forceFill(['two_factor_secret' => 'x', 'two_factor_confirmed_at' => now()])->save();

        $this->login($this->staff)->assertStatus(403);
        $this->assertSame(0, $this->staff->tokens()->count());
    }

    // ============================ 2. Request headers =================================

    public function test_valid_bearer_header_authenticates(): void
    {
        $token = $this->login($this->staff)->json('token');

        $this->api($token)->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('user.id', $this->staff->id)
            ->assertJsonPath('token.abilities', [TokenAbilities::READ, TokenAbilities::WRITE]);
    }

    public function test_missing_malformed_or_wrong_tokens_get_a_json_401_that_names_the_scheme(): void
    {
        foreach (['', 'garbage', '999|doesnotexist'] as $bad) {
            $this->app['auth']->forgetGuards();
            $request = $bad === '' ? $this : $this->withToken($bad);

            $request->getJson('/api/products')
                ->assertStatus(401)
                ->assertHeader('WWW-Authenticate', 'Bearer')
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'Bearer'));
        }
    }

    public function test_a_client_that_forgets_the_accept_header_still_gets_json_not_a_redirect(): void
    {
        $response = $this->get('/api/products'); // plain GET, no Accept: application/json

        $response->assertStatus(401);
        $response->assertHeader('Content-Type', 'application/json');
    }

    public function test_token_in_the_url_is_not_accepted(): void
    {
        $token = $this->login($this->staff)->json('token');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/products?token=' . urlencode($token) . '&api_token=' . urlencode($token))->assertStatus(401);
    }

    public function test_the_bearer_scheme_is_required(): void
    {
        $token = $this->login($this->staff)->json('token');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => $token])->getJson('/api/products')->assertStatus(401);
    }

    public function test_responses_are_not_cacheable_and_not_sniffable(): void
    {
        $response = $this->login($this->staff);

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->api($response->json('token'))->getJson('/api/products')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_browsers_on_other_origins_get_no_cors_permission_by_default(): void
    {
        $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'GET'])
            ->options('/api/products')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    // ============================ 3. Route protection ================================

    public function test_every_protected_route_rejects_unauthenticated_requests(): void
    {
        $category = Category::create(['name' => 'C']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'P', 'sku' => 'P1', 'selling_price' => 1, 'quantity' => 1, 'low_stock_threshold' => 1]);

        $routes = [
            ['GET', '/api/me'], ['POST', '/api/logout'], ['POST', '/api/logout-all'],
            ['GET', '/api/tokens'], ['DELETE', '/api/tokens/1'],
            ['GET', '/api/products'], ['POST', '/api/products'], ['GET', "/api/products/{$product->id}"],
            ['PUT', "/api/products/{$product->id}"], ['DELETE', "/api/products/{$product->id}"], ['GET', '/api/low-stock'],
            ['GET', '/api/categories'], ['POST', '/api/categories'], ['GET', "/api/categories/{$category->id}"],
            ['PUT', "/api/categories/{$category->id}"], ['DELETE', "/api/categories/{$category->id}"],
            ['GET', '/api/stock-movements'], ['POST', '/api/stock-movements'],
            ['GET', '/api/staff'], ['POST', '/api/staff'], ['DELETE', "/api/staff/{$this->staff->id}"],
        ];

        foreach ($routes as [$method, $uri]) {
            $this->app['auth']->forgetGuards();
            $this->json($method, $uri)->assertStatus(401, "{$method} {$uri} must require a token");
        }
    }

    public function test_a_browser_session_alone_does_not_open_the_api(): void
    {
        $this->actingAs($this->owner); // logged in on the website, but sends no bearer token

        $this->getJson('/api/products')->assertStatus(401);
        $this->getJson('/api/staff')->assertStatus(401);
    }

    public function test_staff_token_can_read_and_record_stock_but_not_administer(): void
    {
        $token = $this->login($this->staff)->json('token');
        $category = Category::create(['name' => 'C']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'P', 'sku' => 'P1', 'selling_price' => 1, 'quantity' => 5, 'low_stock_threshold' => 1]);

        $this->api($token)->getJson('/api/products')->assertOk();
        $this->api($token)->getJson('/api/categories')->assertOk();
        $this->api($token)->postJson('/api/stock-movements', [
            'product_id' => $product->id, 'type' => 'in', 'quantity' => 3, 'reason' => 'restock',
        ])->assertCreated();

        $this->api($token)->postJson('/api/categories', ['name' => 'Nope'])->assertStatus(403);
        $this->api($token)->deleteJson("/api/products/{$product->id}")->assertStatus(403);
        $this->api($token)->getJson('/api/staff')->assertStatus(403);
    }

    public function test_a_read_only_token_cannot_write_even_for_an_owner(): void
    {
        $token = $this->tokenWith($this->owner, [TokenAbilities::READ]);

        $this->api($token)->getJson('/api/products')->assertOk();
        $this->api($token)->postJson('/api/categories', ['name' => 'X'])
            ->assertStatus(403)
            ->assertJsonPath('required_abilities', [TokenAbilities::CATALOG]);
        $this->api($token)->getJson('/api/staff')->assertStatus(403);
        $this->api($token)->postJson('/api/stock-movements', [])->assertStatus(403);
        $this->assertSame(0, Category::count());
    }

    public function test_a_token_without_the_read_ability_cannot_read(): void
    {
        $token = $this->tokenWith($this->staff, [TokenAbilities::WRITE]);

        $this->api($token)->getJson('/api/products')->assertStatus(403);
    }

    public function test_the_role_still_limits_a_broad_token(): void
    {
        // Policy check is independent of the token: a staff user holding an owner-grade token
        // (e.g. role changed after issue) is still stopped by the role.
        $token = $this->tokenWith($this->staff, TokenAbilities::for($this->owner));

        $this->api($token)->postJson('/api/categories', ['name' => 'X'])->assertStatus(403);
        $this->api($token)->getJson('/api/staff')->assertStatus(403);
    }

    public function test_owner_token_can_administer(): void
    {
        $token = $this->login($this->owner)->json('token');

        $this->api($token)->postJson('/api/categories', ['name' => 'Fresh'])->assertCreated();
        $this->api($token)->getJson('/api/staff')->assertOk();
    }

    public function test_the_stock_audit_log_is_owner_only_as_on_the_web(): void
    {
        $this->api($this->tokenWith($this->staff, TokenAbilities::for($this->staff)))
            ->getJson('/api/stock-movements')->assertStatus(403);

        $this->api($this->tokenWith($this->owner, TokenAbilities::for($this->owner)))
            ->getJson('/api/stock-movements')->assertOk();
    }

    public function test_repeated_bad_tokens_from_one_address_are_throttled(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->api("1|guess{$i}")->getJson('/api/me')->assertStatus(401);
        }

        $this->api('1|guess30')->getJson('/api/me')->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_successful_requests_do_not_count_as_failures(): void
    {
        $token = $this->tokenWith($this->staff, [TokenAbilities::READ]);

        for ($i = 0; $i < 40; $i++) {
            $this->api($token)->getJson('/api/me')->assertOk();
        }
    }

    public function test_malformed_login_input_is_a_validation_error_not_a_crash(): void
    {
        $this->postJson('/api/login', ['email' => ['a'], 'password' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_accented_spellings_of_an_email_share_one_login_allowance(): void
    {
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/login', ['email' => 'admin@shop.test', 'password' => 'wrong']);
        }

        $this->postJson('/api/login', ['email' => 'ádmin@shop.test', 'password' => 'wrong'])->assertStatus(429);
    }

    public function test_a_user_can_list_their_tokens_without_seeing_secrets(): void
    {
        $this->tokenWith($this->owner, [TokenAbilities::READ], 'someone-else');
        $this->tokenWith($this->staff, [TokenAbilities::READ], 'tablet');
        $phone = $this->tokenWith($this->staff, [TokenAbilities::READ], 'phone');

        $response = $this->api($phone)->getJson('/api/tokens')->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(['phone', 'tablet'], array_column($response->json('data'), 'name'));
        $this->assertSame([true, false], array_column($response->json('data'), 'current'));
        $this->assertStringNotContainsString('sst_', $response->getContent());
        $this->assertArrayNotHasKey('token', $response->json('data.0'));
    }

    public function test_one_token_can_be_revoked_but_never_another_users(): void
    {
        $lost = $this->tokenWith($this->staff, [TokenAbilities::READ], 'lost');
        $mine = $this->tokenWith($this->staff, [TokenAbilities::READ], 'mine');
        $theirs = $this->tokenWith($this->owner, [TokenAbilities::READ], 'owner');

        $this->api($mine)->deleteJson('/api/tokens/' . explode('|', $theirs)[0])->assertNotFound();
        $this->api($theirs)->getJson('/api/me')->assertOk();

        $this->api($mine)->deleteJson('/api/tokens/' . explode('|', $lost)[0])->assertOk();
        $this->api($lost)->getJson('/api/me')->assertStatus(401);
        $this->api($mine)->getJson('/api/me')->assertOk();
    }

    public function test_a_role_change_revokes_all_tokens(): void
    {
        $token = $this->tokenWith($this->staff, [TokenAbilities::READ]);

        $this->staff->update(['role' => 'owner']);

        $this->api($token)->getJson('/api/me')->assertStatus(401);
    }

    // ============================ Token lifecycle ====================================

    public function test_expired_tokens_are_rejected(): void
    {
        $token = $this->login($this->staff)->json('token');
        $this->api($token)->getJson('/api/me')->assertOk();

        $this->travel(7)->days();
        $this->travel(1)->minutes();

        $this->api($token)->getJson('/api/me')->assertStatus(401);
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $phone = $this->login($this->staff, ['device_name' => 'phone'])->json('token');
        $tablet = $this->login($this->staff, ['device_name' => 'tablet'])->json('token');

        $this->api($phone)->postJson('/api/logout')->assertOk();

        $this->api($phone)->getJson('/api/me')->assertStatus(401);
        $this->api($tablet)->getJson('/api/me')->assertOk();
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $phone = $this->login($this->staff, ['device_name' => 'phone'])->json('token');
        $tablet = $this->login($this->staff, ['device_name' => 'tablet'])->json('token');

        $this->api($phone)->postJson('/api/logout-all')->assertOk()->assertJsonPath('revoked', 2);

        $this->api($phone)->getJson('/api/me')->assertStatus(401);
        $this->api($tablet)->getJson('/api/me')->assertStatus(401);
    }

    public function test_deactivated_user_loses_access_immediately_and_tokens_are_revoked(): void
    {
        $token = $this->login($this->staff)->json('token');
        $this->api($token)->getJson('/api/products')->assertOk();

        $this->staff->update(['is_active' => false]);

        $this->assertSame(0, $this->staff->tokens()->count());
        $this->api($token)->getJson('/api/products')->assertStatus(401);

        // and re-activating the account does not resurrect the old token
        $this->staff->update(['is_active' => true]);
        $this->api($token)->getJson('/api/products')->assertStatus(401);
    }

    public function test_an_inactive_account_that_still_holds_a_token_is_stopped_by_middleware(): void
    {
        $token = $this->tokenWith($this->staff, [TokenAbilities::READ]);
        DB::table('users')->where('id', $this->staff->id)->update(['is_active' => false]); // bypasses model events

        $this->api($token)->getJson('/api/products')->assertStatus(403);
        $this->assertSame(0, $this->staff->tokens()->count(), 'the token is revoked on first use');
    }

    public function test_password_change_revokes_all_tokens(): void
    {
        $token = $this->login($this->staff)->json('token');

        $this->staff->update(['password' => 'a-brand-new-password']);

        $this->api($token)->getJson('/api/me')->assertStatus(401);
    }

    public function test_changing_other_profile_fields_keeps_tokens(): void
    {
        $token = $this->login($this->staff)->json('token');

        $this->staff->update(['name' => 'Renamed']);

        $this->api($token)->getJson('/api/me')->assertOk();
    }

    public function test_deleting_a_staff_member_through_the_api_revokes_their_tokens(): void
    {
        $staffToken = $this->login($this->staff)->json('token');
        $ownerToken = $this->login($this->owner)->json('token');

        $this->api($ownerToken)->deleteJson("/api/staff/{$this->staff->id}")->assertOk();

        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->staff->id)->count());
        $this->api($staffToken)->getJson('/api/me')->assertStatus(401);
    }

    // ============================ Abuse limits =======================================

    public function test_page_size_is_capped(): void
    {
        $category = Category::create(['name' => 'C']);
        foreach (range(1, 3) as $i) {
            Product::create(['category_id' => $category->id, 'name' => "P{$i}", 'sku' => "P{$i}", 'selling_price' => 1, 'quantity' => 1, 'low_stock_threshold' => 1]);
        }
        $token = $this->login($this->staff)->json('token');

        $this->api($token)->getJson('/api/products?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->api($token)->getJson('/api/products?per_page=0')->assertOk()->assertJsonPath('meta.per_page', 1);
        $this->api($token)->getJson('/api/products?per_page=-5')->assertOk()->assertJsonPath('meta.per_page', 1);
    }

    public function test_authenticated_requests_are_rate_limited_per_user(): void
    {
        $token = $this->tokenWith($this->staff, [TokenAbilities::READ]);

        for ($i = 0; $i < 120; $i++) {
            $this->api($token)->getJson('/api/me')->assertOk();
        }

        $this->api($token)->getJson('/api/me')->assertStatus(429)->assertHeader('Retry-After');

        // another user is unaffected
        $other = $this->tokenWith($this->owner, [TokenAbilities::READ]);
        $this->api($other)->getJson('/api/me')->assertOk();
    }
}

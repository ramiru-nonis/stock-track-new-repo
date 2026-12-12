<?php

namespace Tests\Feature;

use App\Livewire\ProductsList;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Search;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Proves the two attacks in docs/SECURITY.md are stopped: CSRF and SQL injection,
 * plus the security headers and the XSS escaping that back them up.
 */
class WebSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => 'owner', 'is_active' => true]);
        $this->category = Category::create(['name' => 'Tools', 'description' => 'Hand tools']);
    }

    private function product(string $name, string $sku): Product
    {
        return Product::create([
            'category_id' => $this->category->id,
            'name' => $name,
            'sku' => $sku,
            'selling_price' => 10,
            'quantity' => 5,
            'low_stock_threshold' => 2,
        ]);
    }

    private function apiToken(): string
    {
        return $this->owner->createToken('test', ['*'])->plainTextToken;
    }

    private function apiGet(string $uri)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->apiToken())->getJson($uri);
    }

    /**
     * Laravel switches CSRF checking OFF while running tests, which would make a CSRF test
     * meaningless. Swap in the real middleware with that shortcut removed.
     */
    private function enableCsrfProtection(): void
    {
        $this->app->singleton(ValidateCsrfToken::class, fn (Application $app) => new class ($app, $app['encrypter']) extends ValidateCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    // ================================ CSRF ===========================================

    public function test_a_forged_post_without_a_token_is_rejected_with_419(): void
    {
        $this->enableCsrfProtection();

        // The attacker's page submits to /logout using the victim's session cookie, but cannot know the token.
        $this->actingAs($this->owner)->post('/logout')->assertStatus(419);

        $this->assertAuthenticatedAs($this->owner); // the victim is still logged in
    }

    public function test_a_wrong_csrf_token_is_rejected(): void
    {
        $this->enableCsrfProtection();

        $this->actingAs($this->owner)
            ->withSession(['_token' => 'the-real-token'])
            ->post('/logout', ['_token' => 'guessed-token'])
            ->assertStatus(419);
    }

    public function test_the_correct_csrf_token_is_accepted_in_a_form_field_or_header(): void
    {
        $this->enableCsrfProtection();

        $this->actingAs($this->owner)
            ->withSession(['_token' => 'the-real-token'])
            ->post('/logout', ['_token' => 'the-real-token'])
            ->assertRedirect();

        $this->actingAs($this->owner)
            ->withSession(['_token' => 'the-real-token'])
            ->withHeader('X-CSRF-TOKEN', 'the-real-token')
            ->post('/logout')
            ->assertRedirect();
    }

    public function test_the_login_and_invitation_forms_are_also_csrf_protected(): void
    {
        $this->enableCsrfProtection();

        $this->post('/login', ['email' => $this->owner->email, 'password' => 'password'])->assertStatus(419);
        $this->post('/staff/activate/some-token', ['password' => 'x'])->assertStatus(419);
        $this->postJson('/livewire/update', [])->assertStatus(419);
    }

    public function test_every_html_form_contains_a_csrf_token(): void
    {
        $this->get('/login')->assertOk()->assertSee('name="_token"', false);
        $this->get('/login')->assertSee('name="csrf-token"', false);
    }

    public function test_state_changing_routes_do_not_accept_get(): void
    {
        // A malicious <img src="https://shop/logout"> issues a GET; it must not do anything.
        $this->actingAs($this->owner)->get('/logout')->assertStatus(405);
    }

    public function test_session_cookie_is_http_only_and_same_site_lax(): void
    {
        $this->assertTrue(config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
    }

    public function test_the_token_api_is_not_exposed_to_csrf_because_it_ignores_cookies(): void
    {
        // No CSRF token needed - but also no cookie authentication: without a bearer token it is a 401.
        $this->enableCsrfProtection();

        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'x'])->assertStatus(401);
        $this->actingAs($this->owner)->getJson('/api/products')->assertStatus(401);
    }

    // ============================ SQL injection ======================================

    /** @return array<string, array{string}> */
    public static function injectionPayloads(): array
    {
        return [
            'tautology' => ["' OR '1'='1"],
            'tautology with comment' => ["' OR 1=1 --"],
            'drop table' => ["'; DROP TABLE products; --"],
            'union select' => ["' UNION SELECT id, email, password, 1, 1, 1, 1, 1, 1 FROM users --"],
            'double quote' => ['" OR ""="'],
            'backslash' => ["\\' OR 1=1 #"],
        ];
    }

    #[DataProvider('injectionPayloads')]
    public function test_sql_injection_payloads_in_the_api_search_find_nothing_and_change_nothing(string $payload): void
    {
        $this->product('Hammer', 'HAM-1');
        $this->product('Saw', 'SAW-1');

        $response = $this->apiGet('/api/products?search=' . urlencode($payload));

        $response->assertOk()->assertJsonCount(0, 'data');   // not "every row", not an error
        $this->assertSame(2, Product::count());              // table still exists, rows intact
        $this->assertSame(1, User::count());                 // nothing was read out of / written to users
    }

    #[DataProvider('injectionPayloads')]
    public function test_sql_injection_payloads_in_the_web_search_box_find_nothing(string $payload): void
    {
        $this->product('Hammer', 'HAM-1');

        $this->actingAs($this->owner);

        Livewire::test(ProductsList::class)
            ->set('search', $payload)
            ->assertViewHas('products', fn ($products) => $products->total() === 0);

        $this->assertSame(1, Product::count());
    }

    public function test_the_search_text_is_sent_as_a_binding_never_inside_the_sql_text(): void
    {
        $payload = "'; DROP TABLE products; --";
        $this->product('Hammer', 'HAM-1');

        DB::flushQueryLog();
        DB::enableQueryLog();
        Product::search($payload)->get();
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $query = $queries->first(fn ($q) => str_contains($q['query'], 'LIKE'));

        $this->assertNotNull($query);
        $this->assertStringNotContainsString('DROP TABLE', $query['query']);   // SQL text is fixed
        $this->assertStringContainsString('?', $query['query']);              // ...with placeholders
        $this->assertContains('%' . $payload . '%', $query['bindings']);       // payload is DATA
    }

    public function test_like_wildcards_typed_by_a_user_are_matched_literally(): void
    {
        $this->product('Hammer', 'HAM-1');
        $this->product('100% Cotton Gloves', 'GLV-1');
        $this->product('Snake_Case Rope', 'ROP-1');

        $this->assertSame(['100% Cotton Gloves'], Product::search('%')->pluck('name')->all());
        $this->assertSame(['Snake_Case Rope'], Product::search('_')->pluck('name')->all());
        $this->assertSame([], Product::search('H%M')->pluck('name')->all());     // not "H<anything>M"
        $this->assertSame(['Hammer'], Product::search('ham')->pluck('name')->all());
    }

    public function test_array_or_oversized_search_input_cannot_crash_the_api(): void
    {
        $this->product('Hammer', 'HAM-1');

        $this->apiGet('/api/products?search[]=a&search[]=b')->assertOk()->assertJsonCount(1, 'data');
        $this->apiGet('/api/products?category_id[]=1')->assertOk();
        $this->apiGet('/api/products?search=' . str_repeat('a', 5000))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(Search::MAX_LENGTH, mb_strlen(Search::clean(str_repeat('a', 5000))));
    }

    public function test_a_malicious_id_in_the_url_is_a_404_not_a_query(): void
    {
        $this->product('Hammer', 'HAM-1');

        $this->apiGet('/api/products/' . rawurlencode('1 OR 1=1'))->assertNotFound();
        $this->apiGet('/api/products/' . rawurlencode("1; DROP TABLE products"))->assertNotFound();
        $this->assertSame(1, Product::count());
    }

    public function test_other_models_search_is_injection_safe_too(): void
    {
        $payload = "' OR 1=1 --";
        Supplier::create(['name' => 'Acme Ltd', 'email' => 'sales@acme.test']);

        $this->assertCount(0, Supplier::search($payload)->get());
        $this->assertCount(0, Category::search($payload)->get());
        $this->assertCount(0, User::search($payload)->get());
        $this->assertCount(1, Supplier::search('acme')->get());   // normal searches still work
        $this->assertCount(1, Supplier::search('@acme.test')->get());
    }

    // ============================ XSS (output escaping) ===============================

    public function test_user_supplied_html_is_escaped_when_rendered(): void
    {
        $this->product('<script>alert("xss")</script>', 'XSS-1');

        $this->actingAs($this->owner);

        Livewire::test(ProductsList::class)
            ->assertDontSeeHtml('<script>alert("xss")</script>')
            ->assertSeeHtml('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;');
    }

    // ============================ Security headers ====================================

    public function test_security_headers_are_sent_on_web_and_api_responses(): void
    {
        foreach ([$this->get('/login'), $this->getJson('/api/me')] as $response) {
            $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $response->assertHeader('Permissions-Policy');
            $this->assertStringContainsString("frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("object-src 'none'", $response->headers->get('Content-Security-Policy'));
        }
    }

    public function test_hsts_is_only_sent_over_https(): void
    {
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

        $this->withServerVariables(['HTTPS' => 'on'])
            ->get('https://localhost/login')
            ->assertHeader('Strict-Transport-Security');
    }
}

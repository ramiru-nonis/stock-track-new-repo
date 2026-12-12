<?php

namespace Tests\Feature;

use App\Livewire\StaffManagement;
use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class StaffInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create(['role' => 'owner', 'is_active' => true]);
    }

    private function invite(string $email = 'new@example.com'): array
    {
        Notification::fake();

        Livewire::actingAs($this->owner)->test(StaffManagement::class)
            ->set('name', 'New Person')
            ->set('email', $email)
            ->call('createStaff')
            ->assertHasNoErrors();

        // The owner must not stay signed in: later steps act as the invited person.
        $this->app['auth']->forgetGuards();

        $user = User::where('email', $email)->firstOrFail();
        $token = null;
        Notification::assertSentTo($user, StaffInvitation::class, function ($n) use (&$token) {
            $token = $n->token;
            return true;
        });

        return [$user, $token];
    }

    public function test_creating_staff_sends_invitation_with_activation_link(): void
    {
        [$user, $token] = $this->invite();

        $this->assertSame('staff', $user->role);
        $this->assertTrue($user->hasPendingInvitation());
        $this->assertNotSame($token, $user->invitation_token, 'only the hash is stored');
        $this->assertSame(hash('sha256', $token), $user->invitation_token);

        $mail = (new StaffInvitation($token, $this->owner->name))->toMail($user);
        $this->assertStringContainsString("/staff/activate/{$token}", $mail->actionUrl);
    }

    public function test_pending_staff_cannot_log_in_before_activating(): void
    {
        [$user] = $this->invite();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_staff_can_activate_with_link_and_set_password(): void
    {
        [$user, $token] = $this->invite();

        $this->get("/staff/activate/{$token}")->assertOk()->assertSee($user->email);

        $this->post("/staff/activate/{$token}", [
            'password' => 'a-Strong-Passw0rd!',
            'password_confirmation' => 'a-Strong-Passw0rd!',
        ])->assertRedirect(route('login'));

        $user->refresh();
        $this->assertFalse($user->hasPendingInvitation());
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('a-Strong-Passw0rd!', $user->password));

        $this->post('/login', ['email' => $user->email, 'password' => 'a-Strong-Passw0rd!']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_link_is_single_use(): void
    {
        [, $token] = $this->invite();
        $payload = ['password' => 'a-Strong-Passw0rd!', 'password_confirmation' => 'a-Strong-Passw0rd!'];

        $this->post("/staff/activate/{$token}", $payload)->assertRedirect(route('login'));
        $this->get("/staff/activate/{$token}")->assertRedirect(route('login'))->assertSessionHasErrors('email');
    }

    public function test_expired_link_is_rejected(): void
    {
        [$user, $token] = $this->invite();
        $user->forceFill(['invitation_expires_at' => now()->subMinute()])->save();

        $this->get("/staff/activate/{$token}")->assertRedirect(route('login'))->assertSessionHasErrors('email');
    }

    public function test_deactivated_staff_link_is_rejected(): void
    {
        [$user, $token] = $this->invite();
        $user->forceFill(['is_active' => false])->save();

        $this->get("/staff/activate/{$token}")->assertRedirect(route('login'));
    }

    public function test_weak_password_is_rejected(): void
    {
        [$user, $token] = $this->invite();

        $this->post("/staff/activate/{$token}", ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->assertTrue($user->fresh()->hasPendingInvitation());
    }

    public function test_resend_invalidates_previous_link(): void
    {
        [$user, $oldToken] = $this->invite();
        Notification::fake();

        Livewire::actingAs($this->owner)->test(StaffManagement::class)->call('resendInvitation', $user->id);

        $newToken = null;
        Notification::assertSentTo($user, StaffInvitation::class, function ($n) use (&$newToken) {
            $newToken = $n->token;
            return true;
        });

        $this->assertNull(User::findByInvitationToken($oldToken));
        $this->assertNotNull(User::findByInvitationToken($newToken));
    }

    public function test_account_is_kept_when_mail_delivery_fails(): void
    {
        // Point the mailer at a closed port so the real send throws.
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
        ]);

        Livewire::actingAs($this->owner)->test(StaffManagement::class)
            ->set('name', 'X Y')->set('email', 'fail@example.com')
            ->call('createStaff')->assertHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'fail@example.com']);
        $this->assertTrue(User::where('email', 'fail@example.com')->first()->hasPendingInvitation());
    }

    public function test_failed_invite_leaves_no_half_created_account(): void
    {
        // Reproduce production before the migration ran: the invitation columns don't exist.
        Schema::table('users', fn ($t) => $t->dropUnique(['invitation_token']));
        Schema::dropColumns('users', ['invitation_token', 'invitation_expires_at']);

        try {
            Livewire::actingAs($this->owner)->test(StaffManagement::class)
                ->set('name', 'Orphan')->set('email', 'orphan@example.com')
                ->call('createStaff');
            $this->fail('Expected the insert to fail without the invitation columns.');
        } catch (\Illuminate\Database\QueryException) {
            // expected
        }

        $this->assertDatabaseMissing('users', ['email' => 'orphan@example.com']);
    }

    public function test_api_staff_creation_sends_invitation_without_password(): void
    {
        Notification::fake();
        $token = $this->owner->createToken('t', ['*'])->plainTextToken;

        $this->withToken($token)->postJson('/api/staff', ['name' => 'Api Staff', 'email' => 'api@example.com'])
            ->assertCreated()->assertJsonPath('invitation_sent', true);

        Notification::assertSentTo(User::where('email', 'api@example.com')->first(), StaffInvitation::class);
    }
}

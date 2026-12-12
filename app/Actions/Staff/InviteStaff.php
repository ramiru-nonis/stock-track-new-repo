<?php

namespace App\Actions\Staff;

use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class InviteStaff
{
    /**
     * Create a staff account that cannot log in yet and e-mail the person a
     * secure activation link where they choose their own password.
     *
     * @return array{0: User, 1: bool} The new user and whether the e-mail was sent.
     */
    public function invite(User $inviter, string $name, string $email): array
    {
        $user = User::create([
            'name' => $name,
            'email' => strtolower($email),
            // Random, never-disclosed password: the account is unusable until activated.
            'password' => Hash::make(Str::random(64)),
            'role' => 'staff',
            'is_active' => true,
        ]);

        return [$user, $this->send($user, $inviter)];
    }

    /** Issue a fresh link (invalidating any previous one) and e-mail it. */
    public function send(User $user, User $inviter): bool
    {
        $token = $user->issueInvitationToken();

        try {
            $user->notify(new StaffInvitation($token, $inviter->name));

            return true;
        } catch (Throwable $e) {
            // Never lose the account because the mail provider hiccuped; the owner can resend.
            Log::error('Staff invitation e-mail failed.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}

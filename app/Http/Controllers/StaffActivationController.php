<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\View\View;

class StaffActivationController extends Controller
{
    use PasswordValidationRules;

    public function show(string $token): View|RedirectResponse
    {
        $user = User::findByInvitationToken($token);

        if (! $user) {
            return $this->invalid();
        }

        return view('auth.activate-account', ['user' => $user, 'token' => $token]);
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $user = User::findByInvitationToken($token);

        if (! $user) {
            return $this->invalid();
        }

        $request->validate(['password' => $this->passwordRules()]);

        $user->forceFill([
            'password' => Hash::make($request->string('password')->toString()),
            'email_verified_at' => now(),
            'invitation_token' => null,
            'invitation_expires_at' => null,
        ])->save();

        return redirect()->route('login')->with('status', 'Your account is activated. You can now sign in.');
    }

    private function invalid(): RedirectResponse
    {
        return redirect()->route('login')->withErrors([
            'email' => 'This invitation link is invalid or has expired. Ask the owner to send you a new one.',
        ]);
    }
}

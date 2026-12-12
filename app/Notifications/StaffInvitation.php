<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StaffInvitation extends Notification
{
    public function __construct(
        public string $token,
        public string $invitedBy,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');
        $days = User::INVITATION_VALID_DAYS;

        return (new MailMessage)
            ->subject("You've been invited to {$app}")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->invitedBy} has created a staff account for you on {$app}.")
            ->line('Click the button below to choose your password and activate your account.')
            ->action('Activate my account', route('staff.activate', ['token' => $this->token]))
            ->line("This link can be used once and expires in {$days} days. If it expires, ask the owner to send you a new invitation.")
            ->line('If you were not expecting this invitation, you can safely ignore this email.');
    }
}

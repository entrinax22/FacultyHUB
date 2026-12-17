<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent when an administrator creates a teacher account. The link is a normal
 * password reset link, so it expires and works once.
 */
class TeacherInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $hours = (int) (config('auth.passwords.users.expire') / 60);

        return (new MailMessage)
            ->subject('Your FacultyHUB teacher account')
            ->greeting("Hello {$notifiable->first_name},")
            ->line('An administrator created a FacultyHUB teacher account for this email address.')
            ->action('Set your password', route('password.reset', [
                'token' => $this->token,
                'email' => $notifiable->email,
            ]))
            ->line("This link works once, for {$hours} hours. After that, choose \"Forgot password?\" on the login page to get a new one.")
            ->line('If you did not expect this account, you can ignore this email.');
    }
}

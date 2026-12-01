<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

class PasswordChangeOtpNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $expiresInMinutes,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your FacultyHUB password change verification code')
            ->greeting('Password change verification')
            ->line('Use the verification code below to confirm your FacultyHUB LMS password change.')
            ->line(new HtmlString(
                '<span style="display:block;margin:8px 0;text-align:center;font-size:28px;font-weight:700;letter-spacing:8px;">'
                .e($this->code)
                .'</span>'
            ))
            ->line("This code expires in {$this->expiresInMinutes} minutes.")
            ->line('Never share this code with anyone, including FacultyHUB staff.')
            ->line('If you did not request a password change, you can ignore this email. Your password will stay the same.');
    }
}

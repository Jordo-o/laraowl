<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountSetupNotification extends Notification
{
    public function __construct(public string $token) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = rtrim(config('app.url'), '/').route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->email,
        ], absolute: false);

        return (new MailMessage)
            ->subject(__('Set up your LaraOwl account'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('An administrator has created a LaraOwl account for you.'))
            ->action(__('Choose your password'), $url)
            ->line(__('This link expires in :minutes minutes and can only be used once.', [
                'minutes' => config('auth.passwords.'.config('fortify.passwords').'.expire'),
            ]))
            ->line(__('If you were not expecting this email, you can ignore it.'));
    }
}

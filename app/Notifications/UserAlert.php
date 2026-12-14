<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class UserAlert extends Notification
{
    use Queueable;

    // Keep the stored notification type compatible with existing records.
    public function databaseType(object $notifiable): string
    {
        return 'App\\Notifications\\RoleBellNotification';
    }


    public function __construct(private readonly array $payload)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return $this->payload;
    }
}

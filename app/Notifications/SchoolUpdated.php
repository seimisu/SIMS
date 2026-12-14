<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SchoolUpdated extends Notification
{
    use Queueable;

    // Keep the stored notification type compatible with existing records.
    public function databaseType(object $notifiable): string
    {
        return 'App\\Notifications\\CoordinatorUpdateInfoNotification';
    }


    /**
     * Create a new notification instance.
     */
    public $coordinator;

    public $action;

    public function __construct($coordinator, $action)
    {
        $this->coordinator = $coordinator;
        $this->action = $action;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    // public function toMail(object $notifiable): MailMessage
    // {
    //     return (new MailMessage)
    //         ->line('The introduction to the notification.')
    //         ->action('Notification Action', url('/'))
    //         ->line('Thank you for using our application!');
    // }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }

    public function toDatabase($notifiable)
    {
        return [
            'title' => 'School has been updated',
            'message' => "The school details have been updated by {$this->coordinator}.",
            'type' => $this->action,
        ];
    }
}

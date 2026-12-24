<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class DocumentCorrection extends Notification
{
    public function __construct(public int $applicationId, public string $message, public string $route) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['application_id' => $this->applicationId, 'message' => $this->message, 'url' => route($this->route, $this->applicationId)];
    }
}

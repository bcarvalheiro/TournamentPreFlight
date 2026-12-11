<?php

namespace App\Notifications;

use App\Models\ImportRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to every admin when a sync run changed nothing (M10, architecture.md
 * "Event import"): the source could not be read, sent no events or too few,
 * or writing failed and was rolled back. Holds no player data.
 */
class SyncAborted extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ImportRun $run) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Event sync aborted ({$this->run->source})")
            ->line('Tonight\'s sync changed nothing. Events stay as they were after the last good run.')
            ->line("Reason: {$this->run->error}");
    }
}

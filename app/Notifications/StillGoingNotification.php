<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "Still going?" to an account with a trainer going (product.md, Notifications).
 * M10 sends it when the sync changes an event's start or shop (reason "changed");
 * the mail is a stub until M12. Only the account's own data: no other player's
 * name or count beyond the event itself (CLAUDE.md rule 1).
 */
class StillGoingNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Event $event,
        public string $reason,
    ) {}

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
            ->subject("Event Updated: Still going to {$this->event->displayTitle()}?")
            ->line('The start time or shop changed. Check the details and update your answer trainer.')
            ->action('See the event', route('events.show', ['event' => $this->event, 'slug' => $this->event->slug()]));
    }
}

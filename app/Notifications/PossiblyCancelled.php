<?php

namespace App\Notifications;

use App\Models\Event;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once to each account with a trainer going when the sync no longer finds
 * an event (product.md, "Possibly cancelled"). Answers are kept. The mail is a
 * stub until M12; only the account's own data (CLAUDE.md rule 1).
 */
class PossiblyCancelled extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Event $event) {}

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
            ->subject("Possibly cancelled: {$this->event->displayTitle()}")
            ->line('This event is no longer in the official listings. Check with the shop before you go.')
            ->action('See the event', route('events.show', ['event' => $this->event, 'slug' => $this->event->slug()]));
    }
}

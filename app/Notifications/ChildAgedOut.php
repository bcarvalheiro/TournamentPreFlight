<?php

namespace App\Notifications;

use App\Models\PlayerProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;

/**
 * Sent once to a parent when trainers on their account turn 13 or older this
 * year (the yearly profiles:refresh-children). They may now have their own
 * account: the parent deletes the trainer, freeing its Pokemon Player ID, and
 * the teen signs up and adds themselves. Keeping them is fine too. Names only:
 * no Pokemon Player ID and no birth year.
 */
class ChildAgedOut extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Models, not names: a queued notification is stored as text, and models are
     * stored as ids only (SerializesModels), so no name sits in the jobs table.
     *
     * @param  Collection<int, PlayerProfile>  $profiles  the aged-out trainers on this account
     */
    public function __construct(public Collection $profiles) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $names = array_values($this->profiles->map(fn (PlayerProfile $profile): string => $profile->name)->all());
        $who = Arr::join($names, ', ', ' and ');
        $isOne = count($names) === 1;

        return (new MailMessage)
            ->subject($isOne ? "{$who} can now have their own account" : "{$who} can now have their own accounts")
            ->line($isOne
                ? "{$who} turns 13 or older this year, so they can have their own Pre-Flight account."
                : "{$who} turn 13 or older this year, so each can have their own Pre-Flight account.")
            ->line('If they want one: delete them from your trainers, then they sign up and add themselves with their own Pokemon Player ID (POP ID). Going answers already given are not moved.')
            ->line('Or keep them on your account: nothing changes, and you can do this any time.')
            ->action('Your trainers', route('profiles.index'));
    }
}

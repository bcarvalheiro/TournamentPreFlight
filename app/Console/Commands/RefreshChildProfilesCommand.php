<?php

namespace App\Console\Commands;

use App\Models\PlayerProfile;
use App\Notifications\ChildAgedOut;
use Illuminate\Console\Command;

/**
 * Yearly, on 1 January (routes/console.php): `is_child` is computed on save,
 * so it goes stale when the year turns (decisions.md, M04 review). Each child
 * trainer is saved again; those who aged out lose `is_child`, and their parent
 * gets one email saying how to give them their own account. The trainer stays
 * on the parent's account until the parent deletes it (decisions.md, 11 Dec).
 */
class RefreshChildProfilesCommand extends Command
{
    protected $signature = 'profiles:refresh-children';

    protected $description = 'Turn off is_child for trainers who aged out and tell their parents';

    public function handle(): int
    {
        // Saved through the model, so the saving hook recomputes is_child. lazyById,
        // because is_child, the filter, changes while we go (Eloquent docs, "Chunking
        // Using Lazy Collections"). Only a real change counts, so a second run
        // emails no one.
        $agedOut = PlayerProfile::query()
            ->where('is_child', true)
            ->lazyById()
            ->filter(function (PlayerProfile $profile): bool {
                $profile->save();

                return $profile->wasChanged('is_child');
            })
            ->collect();

        // One email per account, naming all its trainers (twins).
        foreach ($agedOut->groupBy('user_id') as $profiles) {
            $names = array_values($profiles->map(fn (PlayerProfile $profile): string => $profile->name)->all());
            $profiles->first()?->user->notify(new ChildAgedOut($names));
        }

        $this->info("Aged out: {$agedOut->count()}");

        return self::SUCCESS;
    }
}

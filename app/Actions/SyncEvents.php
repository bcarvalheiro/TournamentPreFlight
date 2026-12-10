<?php

namespace App\Actions;

use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Data\Import\SyncReport;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\ImportRun;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\PossiblyCancelled;
use App\Notifications\StillGoingNotification;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The nightly sync (M10, architecture.md "Event import"): reads the bound
 * EventSource and brings our events and their shops in line with it. Knows
 * nothing about any one source. Every event is saved through the model, one
 * at a time, so the saving hook keeps ends_at right (decisions.md, M04 review).
 */
final class SyncEvents
{
    /** @var array<string, Shop> shops met in this run, by league ID */
    private array $shopsByLeague = [];

    /** @var array<string, Shop> shops met in this run, by "name|city" key */
    private array $shopsByNameKey = [];

    /** @var list<Event> events whose start or shop changed, notified after the commit */
    private array $changedEvents = [];

    /** @var list<Event> events flagged possibly cancelled tonight, notified after the commit */
    private array $flaggedEvents = [];

    public function __construct(private EventSource $source) {}

    /**
     * Fetches first, outside any transaction, then writes everything in one
     * transaction. A dry run does the whole run and rolls it back, so its counts
     * are exactly what a real run would give (new shops included).
     */
    public function handle(bool $dryRun = false): SyncReport
    {
        $startedAt = now();
        $imported = $this->source->upcoming();

        DB::beginTransaction();

        try {
            $report = $this->write($imported, $startedAt);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        if ($dryRun) {
            DB::rollBack();

            return $report;
        }

        DB::commit();

        // Only after the commit, so a rolled-back or dry run never emails anyone.
        foreach ($this->changedEvents as $event) {
            Notification::send($this->goingAccounts($event), new StillGoingNotification($event, reason: 'changed'));
        }

        foreach ($this->flaggedEvents as $event) {
            Notification::send($this->goingAccounts($event), new PossiblyCancelled($event));
        }

        return $report;
    }

    /**
     * @param  list<ImportedEvent>  $imported
     */
    private function write(array $imported, CarbonInterface $startedAt): SyncReport
    {
        $created = $updated = $unchanged = 0;

        $existing = Event::query()
            ->whereIn('official_guid', array_map(fn (ImportedEvent $event): string => $event->guid, $imported))
            ->get()
            ->keyBy('official_guid');

        foreach ($imported as $importedEvent) {
            $attributes = [
                'shop_id' => $this->shopFor($importedEvent)->id,
                'type' => $importedEvent->type,
                'title' => $importedEvent->title,
                'starts_at' => $importedEvent->startsAt,
                'cost_cents' => $importedEvent->costCents,
                'official_url' => $importedEvent->officialUrl,
                'display_id' => $importedEvent->displayId,
            ];

            $event = $existing->get($importedEvent->guid);

            if ($event === null) {
                Event::create([
                    ...$attributes,
                    'official_guid' => $importedEvent->guid,
                    'source' => $this->source->key(),
                    'status' => EventStatus::Listed,
                    'last_seen_at' => now(),
                ]);
                $created++;

                continue;
            }

            // A new start or shop is significant (product.md, "Event changed"): going
            // answers become unconfirmed and their accounts are asked again. Any other
            // change (title, fee, ID, type) is saved silently.
            // Seen again, so no longer possibly cancelled (cleared silently).
            $event->fill([...$attributes, 'possibly_cancelled_at' => null]);
            $isSignificant = $event->isDirty(['starts_at', 'shop_id']);
            $event->isDirty() ? $updated++ : $unchanged++;

            $event->fill(['last_seen_at' => now(), ...($isSignificant ? ['changed_at' => now()] : [])])->save();

            if ($isSignificant) {
                $event->attendances()->update(['confirmed_at' => null]); // no hooks on Attendance
                $this->changedEvents[] = $event;
            }
        }

        $flagged = $this->flagMissing($imported);

        ImportRun::create([
            'source' => $this->source->key()->value,
            'started_at' => $startedAt,
            'finished_at' => now(),
            'status' => 'ok',
            'events_created' => $created,
            'events_updated' => $updated,
            'events_unchanged' => $unchanged,
            'events_flagged' => $flagged,
        ]);

        return new SyncReport($created, $updated, $unchanged, $flagged);
    }

    /**
     * Upcoming listed events from this source that tonight's import did not
     * contain get possibly_cancelled_at, once; their answers stay. Another
     * source's events, past, hidden and cancelled ones are left alone.
     *
     * @param  list<ImportedEvent>  $imported
     */
    private function flagMissing(array $imported): int
    {
        $missing = Event::query()
            ->upcoming()
            ->where('source', $this->source->key())
            ->whereNull('possibly_cancelled_at')
            ->whereNotIn('official_guid', array_map(fn (ImportedEvent $event): string => $event->guid, $imported))
            ->get();

        foreach ($missing as $event) {
            $event->fill(['possibly_cancelled_at' => now()])->save();
            $this->flaggedEvents[] = $event;
        }

        return $missing->count();
    }

    /**
     * The accounts with at least one trainer going to the event, each once.
     *
     * @return Collection<int, User>
     */
    private function goingAccounts(Event $event): Collection
    {
        return User::query()
            ->whereHas('playerProfiles.attendances', fn (Builder $query) => $query->where('event_id', $event->id))
            ->get();
    }

    /**
     * The event's shop: one with this league ID, else one with the same name and
     * city (a shop added by hand, or seeded), else a new one. A known shop keeps
     * its name and address; only what it lacks is filled in, so the first
     * spelling seen wins and an admin's edits are never overwritten.
     */
    private function shopFor(ImportedEvent $event): Shop
    {
        $nameKey = mb_strtolower("{$event->shopName}|{$event->city}");

        $shop = $this->shopsByLeague[$event->leagueId]
            ?? Shop::query()->where('league_id', $event->leagueId)->orderBy('id')->first()
            ?? $this->shopsByNameKey[$nameKey]
            ?? Shop::query()->where('official_name_key', $nameKey)->first();

        if ($shop === null) {
            $shop = Shop::create([
                'name' => $event->shopName,
                'address' => $event->shopAddress,
                'city' => $event->city,
                'league_id' => $event->leagueId,
                'district' => $event->district,
                'latitude' => $event->latitude,
                'longitude' => $event->longitude,
                'official_name_key' => $nameKey,
            ]);
        } else {
            $shop->league_id ??= $event->leagueId;
            $shop->district ??= $event->district;
            $shop->latitude ??= $event->latitude;
            $shop->longitude ??= $event->longitude;
            $shop->save(); // writes only when something was filled
        }

        // Remembered under the shop's own key, not this event's spelling, so the
        // result never depends on the order the source lists events in.
        $this->shopsByLeague[$event->leagueId] = $shop;
        $this->shopsByNameKey[$shop->official_name_key] = $shop;

        return $shop;
    }
}

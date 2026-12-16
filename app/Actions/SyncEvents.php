<?php

namespace App\Actions;

use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Data\Import\SyncReport;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\Event;
use App\Models\ImportRun;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\PossiblyCancelled;
use App\Notifications\StillGoingNotification;
use App\Notifications\SyncAborted;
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
     *
     * A run that cannot be trusted changes nothing and is aborted: the source
     * could not be read, sent no events, or sent under half of the last good
     * run (a broken feed would otherwise flag the whole calendar), or writing
     * threw and was rolled back.
     */
    public function handle(bool $dryRun = false): SyncReport
    {
        $startedAt = now();
        $key = $this->source->key()->value;

        try {
            $imported = $this->source->upcoming();
        } catch (Throwable $exception) {
            return $this->abort("{$key} could not be read: {$exception->getMessage()}", $startedAt, $dryRun);
        }

        if ($imported === []) {
            return $this->abort("{$key} sent no events", $startedAt, $dryRun);
        }

        $lastGoodCount = $this->lastGoodRunCount();

        if (count($imported) < $lastGoodCount / 2) {
            return $this->abort(sprintf('%s sent %d events, under half of the last good run (%d)', $key, count($imported), $lastGoodCount), $startedAt, $dryRun);
        }

        DB::beginTransaction();

        try {
            $report = $this->write($imported, $startedAt);
        } catch (Throwable $exception) {
            DB::rollBack();
            report($exception); // the stack trace goes to the log; the admins get the reason

            return $this->abort("writing failed and was rolled back: {$exception->getMessage()}", $startedAt, $dryRun);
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
     * Records the aborted run and mails every admin; a dry run does neither.
     */
    private function abort(string $reason, CarbonInterface $startedAt, bool $dryRun): SyncReport
    {
        if (! $dryRun) {
            $run = ImportRun::create([
                'source' => $this->source->key()->value,
                'started_at' => $startedAt,
                'finished_at' => now(),
                'status' => 'aborted',
                'error' => $reason,
            ]);

            Notification::send(User::query()->where('is_admin', true)->get(), new SyncAborted($run));
        }

        return new SyncReport(0, 0, 0, 0, abortedBecause: $reason);
    }

    /**
     * How many events the last ok run of this source received; 0 before any.
     */
    private function lastGoodRunCount(): int
    {
        $run = ImportRun::query()
            ->where('source', $this->source->key()->value)
            ->where('status', 'ok')
            ->latest('id')
            ->first();

        return $run === null ? 0 : $run->events_created + $run->events_updated + $run->events_unchanged;
    }

    /**
     * @param  list<ImportedEvent>  $imported
     */
    private function write(array $imported, CarbonInterface $startedAt): SyncReport
    {
        $created = $updated = $unchanged = 0;

        // An event we already have is found by guid, then by official URL: a
        // player may have submitted it before the source listed it.
        $byGuid = Event::query()
            ->whereIn('official_guid', array_map(fn (ImportedEvent $event): string => $event->guid, $imported))
            ->get()
            ->keyBy('official_guid');

        $byUrl = Event::query()
            ->whereIn('official_url', array_filter(array_map(fn (ImportedEvent $event): ?string => $event->officialUrl, $imported)))
            ->get()
            ->keyBy('official_url');

        // Identical twins (decisions.md, 11 Dec): untitled, ID-less events at one shop,
        // start and type are one event. Keep one per slot, the one we already have
        // if any, else the first listed; the rest are skipped.
        /** @var array<string, array{int, ImportedEvent}> $kept slot => [shop id, event] */
        $kept = [];

        foreach ($imported as $importedEvent) {
            $shopId = $this->shopFor($importedEvent)->id;
            $slot = $this->isUntitled($importedEvent)
                ? $this->slotOf($shopId, $importedEvent->startsAt, $importedEvent->type)
                : "guid|{$importedEvent->guid}";

            if (! isset($kept[$slot]) || (! $byGuid->has($kept[$slot][1]->guid) && $byGuid->has($importedEvent->guid))) {
                $kept[$slot] = [$shopId, $importedEvent];
            }
        }

        // Our untitled events whose own copy is not in tonight's import, by slot: a
        // twin sent instead takes the event over (its guid), so the source dropping
        // either copy neither flags the event nor makes a second one.
        $orphans = Event::query()
            ->upcoming()
            ->where('source', $this->source->key())
            ->whereNull('title')
            ->whereNull('display_id')
            ->whereNotIn('official_guid', array_map(fn (ImportedEvent $event): string => $event->guid, $imported))
            ->get()
            ->keyBy(fn (Event $event): string => $this->slotOf($event->shop_id, $event->starts_at, $event->type));

        foreach ($kept as $slot => [$shopId, $importedEvent]) {
            $attributes = [
                'shop_id' => $shopId,
                'type' => $importedEvent->type,
                'title' => $importedEvent->title,
                'starts_at' => $importedEvent->startsAt,
                'cost_cents' => $importedEvent->costCents,
                'official_url' => $importedEvent->officialUrl,
                'display_id' => $importedEvent->displayId,
            ];

            $event = $byGuid->get($importedEvent->guid)
                ?? ($importedEvent->officialUrl === null ? null : $byUrl->get($importedEvent->officialUrl))
                ?? ($this->isUntitled($importedEvent) ? $orphans->pull($slot) : null);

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
            // A matched player event is taken over by the source: it gets the guid,
            // and a pending one is listed. Hidden and cancelled were an admin's call.
            $event->fill([
                ...$attributes,
                'official_guid' => $importedEvent->guid,
                'source' => $this->source->key(),
                'status' => $event->status === EventStatus::Pending ? EventStatus::Listed : $event->status,
                'possibly_cancelled_at' => null,
            ]);
            $isSignificant = $event->isDirty(['starts_at', 'shop_id']);
            $event->isDirty() ? $updated++ : $unchanged++;

            $event->fill(['last_seen_at' => now(), ...($isSignificant ? ['changed_at' => now()] : [])])->save();

            if ($isSignificant) {
                $event->attendances()->update(['confirmed_at' => null]); // no hooks on Attendance

                // Only a listed event asks again: a hidden one's page is closed to
                // players, and a cancelled one has nothing left to answer.
                if ($event->status === EventStatus::Listed) {
                    $this->changedEvents[] = $event;
                }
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
     * An event with nothing to tell it from a twin at the same slot: no title
     * and no tournament ID (the source's standing league sessions).
     */
    private function isUntitled(ImportedEvent $event): bool
    {
        return $event->title === null && $event->displayId === null;
    }

    /**
     * The key identical twins share: shop, start (UTC, to the second) and type.
     */
    private function slotOf(int $shopId, CarbonInterface $startsAt, EventType $type): string
    {
        return "{$shopId}|{$startsAt->utc()->format('Y-m-d H:i:s')}|{$type->value}";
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

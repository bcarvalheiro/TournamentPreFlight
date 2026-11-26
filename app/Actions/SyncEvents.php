<?php

namespace App\Actions;

use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Data\Import\SyncReport;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\ImportRun;
use App\Models\Shop;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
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

        $dryRun ? DB::rollBack() : DB::commit();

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

            // Significant changes (start, shop) get their own handling in Slice 5.
            $event->fill($attributes)->isDirty() ? $updated++ : $unchanged++;
            $event->fill(['last_seen_at' => now()])->save();
        }

        ImportRun::create([
            'source' => $this->source->key()->value,
            'started_at' => $startedAt,
            'finished_at' => now(),
            'status' => 'ok',
            'events_created' => $created,
            'events_updated' => $updated,
            'events_unchanged' => $unchanged,
        ]);

        return new SyncReport($created, $updated, $unchanged, flagged: 0);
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

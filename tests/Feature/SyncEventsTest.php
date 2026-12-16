<?php

use App\Actions\SyncEvents;
use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Enums\EventSourceKey;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Models\Attendance;
use App\Models\Event;
use App\Models\ImportRun;
use App\Models\PlayerProfile;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\PossiblyCancelled;
use App\Notifications\StillGoingNotification;
use App\Notifications\SyncAborted;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;

/*
 * The nightly sync (M10, architecture.md "Event import"). It reads whichever
 * EventSource is bound; these tests use pokedata with a saved response, except
 * the last, which proves any source works.
 */

it('creates every event and its shop once, and records the run', function () {
    $this->freezeTime();
    fakePokedata(pokedataFixture());

    $report = app(SyncEvents::class)->handle();

    expect($report)->created->toBe(816)->updated->toBe(0)->unchanged->toBe(0)->flagged->toBe(0)
        ->and(Event::count())->toBe(816)
        ->and(Event::where('source', EventSourceKey::Pokedata)->where('status', EventStatus::Listed)->count())->toBe(816)
        ->and(Shop::count())->toBe(39); // Templars Arena is two shops, one per league (decisions.md, 16 Dec)

    // Templars Arena, Tuesday 1 Dec 19:00 Lisbon, which is 19:00 UTC in winter.
    $event = Event::firstWhere('official_guid', '0d1855b0-3bc3-4141-aee9-ce86601af4cf');
    expect($event)
        ->type->toBe(EventType::Casual)
        ->title->toBe('Liga Pokémon TCG Semanal Competitive')
        ->display_id->toBe('26-12-000699')
        ->cost_cents->toBe(500)
        ->and($event->starts_at->toDateTimeString())->toBe('2026-12-01 19:00:00')
        ->and($event->ends_at->toDateTimeString())->toBe('2026-12-01 21:00:00') // casual: 2 hours
        ->and($event->last_seen_at?->toDateTimeString())->toBe(now()->toDateTimeString()) // stored to the second
        ->and($event->shop)
        ->name->toBe('TEMPLARS ARENA LISBOA')
        ->league_id->toBe('6243605')
        ->district->toBe('Lisboa')
        ->latitude->toBe(38.7509)
        ->longitude->toBe(-9.31553);

    expect(ImportRun::sole())
        ->source->toBe('pokedata')
        ->status->toBe('ok')
        ->events_created->toBe(816)
        ->events_updated->toBe(0)
        ->events_unchanged->toBe(0);
});

it('creates and updates nothing on a second run', function () {
    fakePokedata(pokedataFixture());

    app(SyncEvents::class)->handle();
    $second = app(SyncEvents::class)->handle();

    expect($second)->created->toBe(0)->updated->toBe(0)->unchanged->toBe(816)
        ->and(Event::count())->toBe(816)
        ->and(Shop::count())->toBe(39)
        ->and(ImportRun::latest('id')->first())
        ->events_created->toBe(0)
        ->events_updated->toBe(0)
        ->events_unchanged->toBe(816);
});

it('brings in a real second night: new events, the one real edit, nothing flagged', function () {
    /*
     * Two saved responses, 8 days apart (docs/pokedata.md, "How far to trust it").
     * Expected counts worked out from the two files, not from the sync: 94 new
     * guids, one changed row (Duelos de Honra's League Challenge on 29 Nov, moved
     * from 15:00 to 14:30), and every event gone since had already happened.
     */
    Notification::fake();
    Http::fake([POKEDATA_ENDPOINT => Http::sequence()
        ->push(pokedataFixture('2026-11-18'))
        ->push(pokedataFixture('2026-11-26'))]);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 03:30', 'Europe/Lisbon'));
    app(SyncEvents::class)->handle();

    $challenge = Event::firstWhere('official_guid', 'cec6c8b7-8cc9-454d-a494-df2bd32e411f');
    $account = User::factory()->create();
    Attendance::factory()->create([
        'event_id' => $challenge->id,
        'player_profile_id' => PlayerProfile::factory()->for($account)->create()->id,
        'confirmed_at' => now(),
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-11-26 03:30', 'Europe/Lisbon'));
    $report = app(SyncEvents::class)->handle();

    expect($report)->created->toBe(94)->updated->toBe(1)->unchanged->toBe(717)->flagged->toBe(0)
        ->and($challenge->fresh()->starts_at->toDateTimeString())->toBe('2026-11-29 14:30:00') // Lisbon is UTC in November
        ->and($challenge->attendances()->whereNotNull('confirmed_at')->count())->toBe(0);
    Notification::assertSentTo($account, StillGoingNotification::class, fn (StillGoingNotification $notification): bool => $notification->event->is($challenge));
});

it('adopts a shop already known by name and city, filling only what it lacks', function () {
    $shop = Shop::factory()->create([
        'name' => 'DECKOUT',
        'city' => 'Almancil',
        'official_name_key' => 'deckout|almancil',
        'address' => 'Address typed by an admin',
        'district' => null,
        'league_id' => null,
    ]);
    fakePokedata([pokedataRow(['shop' => 'DECKOUT', 'city' => 'Almancil', 'league' => '26062297', 'state' => 'Faro'])]);

    app(SyncEvents::class)->handle();

    expect(Shop::count())->toBe(1)
        ->and(Event::sole()->shop_id)->toBe($shop->id)
        ->and($shop->fresh())
        ->league_id->toBe('26062297')
        ->district->toBe('Faro')
        ->address->toBe('Address typed by an admin');
});

it('works with any event source, not only pokedata', function () {
    app()->instance(EventSource::class, new class implements EventSource
    {
        public function key(): EventSourceKey
        {
            return EventSourceKey::Pokedata;
        }

        public function upcoming(): array
        {
            return [new ImportedEvent(
                guid: 'another-source-0001',
                type: EventType::Cup,
                title: 'Spring Cup',
                startsAt: CarbonImmutable::parse('2027-04-10 09:00', 'UTC'),
                officialUrl: null,
                displayId: null,
                shopName: 'Carta Alta',
                shopAddress: 'Rua Central 1, Porto',
                city: 'Porto',
                leagueId: '1234',
                costCents: 1500,
                district: 'Porto',
                latitude: null,
                longitude: null,
            )];
        }
    });

    app(SyncEvents::class)->handle();

    expect(Event::sole())
        ->official_guid->toBe('another-source-0001')
        ->type->toBe(EventType::Cup)
        ->cost_cents->toBe(1500)
        ->and(Event::sole()->shop->name)->toBe('Carta Alta');
});

/**
 * Sync one pokedata row, then answer the next sync with the changed row. Returns
 * the event and three accounts: A with two trainers going, B with one, and C
 * going to a different event. Every answer starts confirmed.
 *
 * @param  array<string, string>  $changes
 * @return array{Event, User, User, User}
 */
function syncedEventWithGoingAccounts(array $changes): array
{
    Http::fake([POKEDATA_ENDPOINT => Http::sequence()
        ->push([pokedataRow()])
        ->push([pokedataRow($changes)])]);
    app(SyncEvents::class)->handle();
    $event = Event::sole();

    [$accountA, $accountB, $accountC] = User::factory()->count(3)->create();
    foreach ([$accountA, $accountA, $accountB] as $account) {
        Attendance::factory()->create([
            'event_id' => $event->id,
            'player_profile_id' => PlayerProfile::factory()->for($account)->create()->id,
            'confirmed_at' => now(),
        ]);
    }
    Attendance::factory()->create([
        // a player-submitted event, so the sync neither updates nor flags it
        'event_id' => Event::factory()->create(['source' => EventSourceKey::Player, 'official_guid' => null])->id,
        'player_profile_id' => PlayerProfile::factory()->for($accountC)->create()->id,
        'confirmed_at' => now(),
    ]);

    return [$event, $accountA, $accountB, $accountC];
}

it('unconfirms the answers and asks each going account once when the start or shop changes', function (array $changes) {
    Notification::fake();
    [$event, $accountA, $accountB, $accountC] = syncedEventWithGoingAccounts($changes);

    $report = app(SyncEvents::class)->handle();

    $event->refresh();
    expect($report->updated)->toBe(1)
        ->and($event->changed_at)->not->toBeNull()
        ->and($event->ends_at->equalTo($event->starts_at->copy()->addHours(2)))->toBeTrue()
        ->and($event->attendances()->count())->toBe(3)
        ->and($event->attendances()->whereNotNull('confirmed_at')->count())->toBe(0)
        ->and(Attendance::whereNotNull('confirmed_at')->count())->toBe(1); // C's other event is untouched

    $isThisChange = fn (StillGoingNotification $notification): bool => $notification->event->is($event) && $notification->reason === 'changed';
    Notification::assertSentToTimes($accountA, StillGoingNotification::class, 1);
    Notification::assertSentTo($accountA, StillGoingNotification::class, $isThisChange);
    Notification::assertSentTo($accountB, StillGoingNotification::class, $isThisChange);
    Notification::assertNotSentTo($accountC, StillGoingNotification::class);
})->with([
    'start moved an hour' => [['when' => '2026-12-05 16:00:00']],
    'another shop' => [['league' => '99999999', 'shop' => 'CARTA ALTA', 'city' => 'Porto']],
]);

it('unconfirms but emails no one when a hidden or cancelled event changes', function (EventStatus $status) {
    Notification::fake();
    [$event] = syncedEventWithGoingAccounts(['when' => '2026-12-05 16:00:00']);
    $event->update(['status' => $status]); // an admin's choice (M11)

    app(SyncEvents::class)->handle();

    expect($event->fresh())->status->toBe($status)->changed_at->not->toBeNull()
        ->and($event->attendances()->whereNotNull('confirmed_at')->count())->toBe(0);
    Notification::assertNothingSent(); // its page is closed or says cancelled: nothing to answer
})->with([
    'hidden' => EventStatus::Hidden,
    'cancelled' => EventStatus::Cancelled,
]);

it('updates a changed title silently', function () {
    Notification::fake();
    [$event] = syncedEventWithGoingAccounts(['name' => 'Winter League']);

    $report = app(SyncEvents::class)->handle();

    expect($report->updated)->toBe(1)
        ->and($event->fresh())
        ->title->toBe('Winter League')
        ->changed_at->toBeNull()
        ->and($event->attendances()->whereNull('confirmed_at')->count())->toBe(0);
    Notification::assertNothingSent();
});

it('sends nothing and unconfirms nothing on a dry run', function () {
    Notification::fake();
    [$event] = syncedEventWithGoingAccounts(['when' => '2026-12-05 16:00:00']);

    app(SyncEvents::class)->handle(dryRun: true);

    expect($event->attendances()->whereNull('confirmed_at')->count())->toBe(0);
    Notification::assertNothingSent();
});

/**
 * Pokedata answers each sync in turn with these lists of rows.
 *
 * @param  list<list<array<string, string>>>  $responses
 */
function pokedataAnswersInTurn(array $responses): void
{
    $sequence = Http::sequence();
    foreach ($responses as $rows) {
        $sequence->push($rows);
    }
    Http::fake([POKEDATA_ENDPOINT => $sequence]);
}

describe('possibly cancelled', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 03:30', 'Europe/Lisbon'));
        $this->rowA = pokedataRow(['guid' => 'aaaaaaaa-0000-0000-0000-000000000001']);
        $this->rowB = pokedataRow(['guid' => 'bbbbbbbb-0000-0000-0000-000000000002', 'when' => '2026-12-06 15:00:00']);
    });

    /**
     * First sync with both events, then a trainer of a new account goes to B.
     */
    function accountGoingToB(): User
    {
        app(SyncEvents::class)->handle();
        $account = User::factory()->create();
        Attendance::factory()->create([
            'event_id' => Event::firstWhere('official_guid', 'bbbbbbbb-0000-0000-0000-000000000002')->id,
            'player_profile_id' => PlayerProfile::factory()->for($account)->create()->id,
        ]);

        return $account;
    }

    it('flags an event that disappeared, keeps its answers and tells its accounts once', function () {
        Notification::fake();
        pokedataAnswersInTurn([[$this->rowA, $this->rowB], [$this->rowA]]);
        $account = accountGoingToB();

        $report = app(SyncEvents::class)->handle();

        $eventB = Event::firstWhere('official_guid', $this->rowB['guid']);
        expect($report->flagged)->toBe(1)
            ->and(ImportRun::latest('id')->first()->events_flagged)->toBe(1)
            ->and($eventB->possibly_cancelled_at)->not->toBeNull()
            ->and($eventB->attendances()->count())->toBe(1)
            ->and(Event::firstWhere('official_guid', $this->rowA['guid'])->possibly_cancelled_at)->toBeNull();
        Notification::assertSentToTimes($account, PossiblyCancelled::class, 1);
        Notification::assertSentTo($account, PossiblyCancelled::class, fn (PossiblyCancelled $notification): bool => $notification->event->is($eventB));
    });

    it('does not flag or notify twice while the event stays missing', function () {
        Notification::fake();
        pokedataAnswersInTurn([[$this->rowA, $this->rowB], [$this->rowA], [$this->rowA]]);
        $account = accountGoingToB();
        app(SyncEvents::class)->handle();

        $third = app(SyncEvents::class)->handle();

        expect($third->flagged)->toBe(0);
        Notification::assertSentToTimes($account, PossiblyCancelled::class, 1);
    });

    it('clears the flag without a notification when the event comes back', function () {
        Notification::fake();
        pokedataAnswersInTurn([[$this->rowA, $this->rowB], [$this->rowA], [$this->rowA, $this->rowB]]);
        $account = accountGoingToB();
        app(SyncEvents::class)->handle();

        app(SyncEvents::class)->handle();

        expect(Event::firstWhere('official_guid', $this->rowB['guid'])->possibly_cancelled_at)->toBeNull();
        Notification::assertSentToTimes($account, PossiblyCancelled::class, 1); // only the first one
    });

    it('never flags past events, other sources\' events, or hidden and cancelled ones', function () {
        Notification::fake();
        $past = Event::factory()->create(['starts_at' => now()->subDays(2)]);
        $player = Event::factory()->create(['source' => EventSourceKey::Player, 'official_guid' => null]);
        $hidden = Event::factory()->create(['status' => EventStatus::Hidden]);
        $cancelled = Event::factory()->create(['status' => EventStatus::Cancelled]);
        fakePokedata([$this->rowA]);

        $report = app(SyncEvents::class)->handle();

        expect($report->flagged)->toBe(0);
        foreach ([$past, $player, $hidden, $cancelled] as $event) {
            expect($event->fresh()->possibly_cancelled_at)->toBeNull();
        }
    });

    it('flags nothing and tells no one on a dry run', function () {
        Notification::fake();
        pokedataAnswersInTurn([[$this->rowA, $this->rowB], [$this->rowA]]);
        accountGoingToB();

        app(SyncEvents::class)->handle(dryRun: true);

        expect(Event::whereNotNull('possibly_cancelled_at')->count())->toBe(0);
        Notification::assertNothingSent();
    });
});

describe('abort', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-26 03:30', 'Europe/Lisbon'));
        [$this->admin, $this->otherAdmin] = User::factory()->count(2)->create(['is_admin' => true]);
        $this->player = User::factory()->create();
    });

    /**
     * Pokedata rows for distinct events, a day apart.
     *
     * @return list<array<string, string>>
     */
    function distinctRows(int $count): array
    {
        return array_map(fn (int $day): array => pokedataRow([
            'guid' => sprintf('cccccccc-0000-0000-0000-%012d', $day),
            'when' => sprintf('2026-12-%02d 15:00:00', $day),
        ]), range(1, $count));
    }

    it('changes nothing, records an aborted run and mails the admins', function (Closure $tonight) {
        Notification::fake();
        Sleep::fake(); // the client's retry pauses
        $tonight(); // first sync: three events; the next answer varies
        app(SyncEvents::class)->handle();

        $report = app(SyncEvents::class)->handle();

        $run = ImportRun::latest('id')->first();
        expect($report->abortedBecause)->not->toBeNull()
            ->and(Event::count())->toBe(3)
            ->and(Event::whereNotNull('possibly_cancelled_at')->count())->toBe(0)
            ->and($run)
            ->status->toBe('aborted')
            ->error->toBe($report->abortedBecause)
            ->events_flagged->toBe(0);
        // Every admin, not only one.
        Notification::assertSentTo([$this->admin, $this->otherAdmin], SyncAborted::class, fn (SyncAborted $notification): bool => $notification->run->is($run));
        Notification::assertNotSentTo($this->player, SyncAborted::class);
    })->with([
        'source unreachable' => fn () => Http::fake([POKEDATA_ENDPOINT => Http::sequence()
            ->push(distinctRows(3))
            ->whenEmpty(Http::response('down', 500))]),
        'empty list' => fn () => pokedataAnswersInTurn([distinctRows(3), []]),
        'under half the last good run' => fn () => pokedataAnswersInTurn([distinctRows(3), distinctRows(1)]),
    ]);

    it('accepts a result of exactly half the last good run', function () {
        Notification::fake();
        pokedataAnswersInTurn([distinctRows(4), distinctRows(2)]);
        app(SyncEvents::class)->handle();

        $report = app(SyncEvents::class)->handle();

        expect($report)->abortedBecause->toBeNull()->flagged->toBe(2)
            ->and(ImportRun::latest('id')->first()->status)->toBe('ok');
        Notification::assertNotSentTo($this->admin, SyncAborted::class);
    });

    it('records nothing and mails no one when a dry run would abort', function () {
        Notification::fake();
        fakePokedata([]);

        $report = app(SyncEvents::class)->handle(dryRun: true);

        expect($report->abortedBecause)->not->toBeNull()
            ->and(ImportRun::count())->toBe(0);
        Notification::assertNothingSent();
    });

    it('rolls everything back on an exception while writing, reports it and aborts', function () {
        Notification::fake();
        Exceptions::fake();
        fakePokedata([pokedataRow()]);
        Event::creating(fn () => throw new RuntimeException('Disk full')); // after the shop is created

        $report = app(SyncEvents::class)->handle();

        expect($report->abortedBecause)->toContain('Disk full')
            ->and(Shop::count())->toBe(0) // the shop created just before is rolled back
            ->and(Event::count())->toBe(0)
            ->and(ImportRun::sole())
            ->status->toBe('aborted')
            ->error->toContain('Disk full');
        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'Disk full');
        Notification::assertSentTo($this->admin, SyncAborted::class);
    });
});

describe('matching', function () {
    /*
     * An event we already have is found by guid, then by official URL
     * (architecture.md "Event import", step 2), and the source takes it over.
     */
    it('merges a player-submitted event with the same guid instead of duplicating it', function () {
        $submitted = Event::factory()->create([
            'source' => EventSourceKey::Player,
            'status' => EventStatus::Pending,
            'official_guid' => pokedataRow()['guid'],
        ]);
        Attendance::factory()->count(2)->create(['event_id' => $submitted->id]);
        fakePokedata([pokedataRow()]);

        $report = app(SyncEvents::class)->handle();

        expect($report)->created->toBe(0)->updated->toBe(1)
            ->and(Event::sole())
            ->id->toBe($submitted->id)
            ->source->toBe(EventSourceKey::Pokedata)
            ->status->toBe(EventStatus::Listed)
            ->and($submitted->attendances()->count())->toBe(2);
    });

    it('matches by official URL when the guid is unknown', function () {
        $url = 'https://www.pokemon.com/us/play-pokemon-pokemon-events/26-12-000699/';
        $submitted = Event::factory()->create([
            'source' => EventSourceKey::Player,
            'official_guid' => null,
            'official_url' => $url,
        ]);
        fakePokedata([pokedataRow(['pokemon_url' => $url])]);

        $report = app(SyncEvents::class)->handle();

        expect($report->abortedBecause)->toBeNull()
            ->and($report)->created->toBe(0)->updated->toBe(1)
            ->and(Event::sole())
            ->id->toBe($submitted->id)
            ->official_guid->toBe(pokedataRow()['guid'])
            ->source->toBe(EventSourceKey::Pokedata);
    });

    it('keeps a hidden event hidden when it merges', function () {
        Event::factory()->create(['status' => EventStatus::Hidden, 'official_guid' => pokedataRow()['guid']]);
        fakePokedata([pokedataRow()]);

        app(SyncEvents::class)->handle();

        expect(Event::sole()->status)->toBe(EventStatus::Hidden);
    });
});

describe('identical twins', function () {
    /*
     * pokedata can keep an event the locator removed, beside the live one: same
     * shop, same minute, no title, no tournament ID, only the guid differs
     * (trial run, 11 Dec: PLAYHUB FARO, 13 Dec 15:00). Such twins are one event
     * (decisions.md, 11 Dec), whichever copy the source keeps sending. The clock
     * is the trial run's night, so the twins stay upcoming.
     */
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 03:30', 'Europe/Lisbon'));
        $this->ghost = pokedataRow(['guid' => '2a0695b3-2b4a-495b-9c64-2aaf535f4c19', 'when' => '2026-12-13 15:00:00']);
        $this->live = pokedataRow(['guid' => '9cad5251-b21a-402a-967b-7c28cb00034d', 'when' => '2026-12-13 15:00:00']);
    });

    it('imports identical twins as one event', function () {
        fakePokedata([$this->ghost, $this->live]);

        $report = app(SyncEvents::class)->handle();

        expect(Event::count())->toBe(1)
            ->and($report)->created->toBe(1);
    });

    it('keeps the event it already has when a twin appears beside it', function () {
        pokedataAnswersInTurn([[$this->live], [$this->ghost, $this->live]]);
        app(SyncEvents::class)->handle();

        $report = app(SyncEvents::class)->handle();

        expect(Event::sole()->official_guid)->toBe($this->live['guid'])
            ->and($report)->created->toBe(0)->updated->toBe(0)->unchanged->toBe(1);
    });

    it('adopts the twin when its own copy disappears, keeping the answers and no flag', function () {
        Notification::fake();
        pokedataAnswersInTurn([[$this->ghost, $this->live], [$this->live]]);
        app(SyncEvents::class)->handle();
        $event = Event::sole();
        Attendance::factory()->create(['event_id' => $event->id]);

        app(SyncEvents::class)->handle();

        expect(Event::sole())
            ->id->toBe($event->id)
            ->official_guid->toBe($this->live['guid'])
            ->possibly_cancelled_at->toBeNull()
            ->and($event->attendances()->count())->toBe(1);
        Notification::assertNothingSent();
    });

    it('never merges events with a title or a tournament ID', function (array $overrides) {
        fakePokedata([
            pokedataRow(['guid' => 'aaaaaaaa-0000-0000-0000-000000000001', ...$overrides[0]]),
            pokedataRow(['guid' => 'aaaaaaaa-0000-0000-0000-000000000002', ...$overrides[1]]),
        ]);

        app(SyncEvents::class)->handle();

        expect(Event::count())->toBe(2);
    })->with([
        'a Liga beside a League Challenge (Plague Legacy, 12 Dec)' => [[
            [],
            ['type' => 'League Challenge', 'product' => 'tcg', 'name' => 'League Challenge - Dezembro', 'pokemon_url' => 'https://www.pokemon.com/us/play-pokemon-pokemon-events/26-12-000111/'],
        ]],
        'two named friendlies (Ventura Games, 28 Nov)' => [[
            ['name' => 'Liga Pokémon', 'pokemon_url' => 'https://www.pokemon.com/us/play-pokemon-pokemon-events/26-11-008059/'],
            ['name' => 'Learn to play Pokemon', 'pokemon_url' => 'https://www.pokemon.com/us/play-pokemon-pokemon-events/26-11-008060/'],
        ]],
    ]);
});

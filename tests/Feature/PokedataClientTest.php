<?php

use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Enums\EventSourceKey;
use App\Enums\EventType;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/*
 * PokedataClient, the first EventSource (M10): one request, the TCG filter from
 * docs/pokedata.md, and the mapping to ImportedEvent. Every response is faked.
 */
const POKEDATA_ENDPOINT = 'https://pokedata.ovh/events/api/_tcg/_country/PT';

/**
 * One pokedata event with only the fields the importer reads.
 *
 * @param  array<string, string>  $overrides
 * @return array<string, string>
 */
function pokedataRow(array $overrides = []): array
{
    return [
        'guid' => '11111111-2222-3333-4444-555555555555',
        'type' => 'nonpremier TCG',
        'name' => '',
        'when' => '2026-12-05 15:00:00',
        'pokemon_url' => 'https://www.pokemon.com/us/pokemon-trainer-club/play-pokemon-tournaments//',
        'shop' => 'DECKOUT',
        'street_address' => 'R. JOÃO PIRES PINTO 39, 8135, PORTUGAL',
        'city' => 'Almancil',
        'league' => '26062297',
        'state' => 'Faro',
        'latitude' => '37.0746',
        'longitude' => '-7.97926',
        'cost' => '',
        ...$overrides,
    ];
}

/**
 * @return list<ImportedEvent>
 */
function upcomingFromPokedata(): array
{
    return app(EventSource::class)->upcoming();
}

it('is the event source the app uses', function () {
    expect(app(EventSource::class)->key())->toBe(EventSourceKey::Pokedata);
});

it('keeps only TCG events from the real response', function () {
    Http::fake([POKEDATA_ENDPOINT => Http::response(
        file_get_contents(base_path('tests/Fixtures/pokedata/pt-tcg-upcoming-2026-11-18.json')),
    )]);

    $types = collect(upcomingFromPokedata())->countBy(fn (ImportedEvent $event) => $event->type->value);

    expect($types->all())->toBe(['casual' => 777, 'challenge' => 29, 'cup' => 10]);
});

it('maps a pokedata event to an imported event', function () {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow([
        'type' => 'League Cup',
        'product' => 'tcg',
        'name' => 'Winter Cup',
        'pokemon_url' => 'https://www.pokemon.com/us/pokemon-trainer-club/play-pokemon-tournaments/26-11-011837/',
    ])])]);

    $event = upcomingFromPokedata()[0];

    expect($event)
        ->guid->toBe('11111111-2222-3333-4444-555555555555')
        ->type->toBe(EventType::Cup)
        ->title->toBe('Winter Cup')
        ->officialUrl->toBe('https://www.pokemon.com/us/pokemon-trainer-club/play-pokemon-tournaments/26-11-011837/')
        ->displayId->toBe('26-11-011837')
        ->shopName->toBe('DECKOUT')
        ->shopAddress->toBe('R. JOÃO PIRES PINTO 39, 8135, PORTUGAL')
        ->city->toBe('Almancil')
        ->leagueId->toBe('26062297');
});

it('treats an empty name and the generic locator URL as missing', function () {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow()])]);

    expect(upcomingFromPokedata()[0])
        ->title->toBeNull()
        ->officialUrl->toBeNull()
        ->displayId->toBeNull();
});

it('drops video game and GO events', function (array $row) {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow($row)])]);

    expect(upcomingFromPokedata())->toBe([]);
})->with([
    'casual VG' => [['type' => 'nonpremier VG']],
    'VG cup' => [['type' => 'League Cup', 'product' => 'vg']],
    'GO challenge' => [['type' => 'League Challenge', 'product' => 'go']],
    'unknown type' => [['type' => 'premier TCG']],
]);

it('reads the start as Lisbon time and keeps it in UTC, across the clock change', function (string $when, string $utc) {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow(['when' => $when])])]);

    $startsAt = upcomingFromPokedata()[0]->startsAt;

    expect($startsAt->timezoneName)->toBe('UTC')
        ->and($startsAt->toDateTimeString())->toBe($utc);
})->with([
    'winter, Lisbon is UTC' => ['2027-03-27 15:00:00', '2027-03-27 15:00:00'],
    'summer, Lisbon is UTC+1' => ['2027-03-28 15:00:00', '2027-03-28 14:00:00'],
]);

it('tries again once after a server error', function () {
    Sleep::fake();
    Http::fake([POKEDATA_ENDPOINT => Http::sequence()->pushStatus(500)->push([pokedataRow()])]);

    expect(upcomingFromPokedata())->toHaveCount(1);
    Http::assertSentCount(2);
});

it('tries again once after a dropped connection', function () {
    Sleep::fake();
    Http::fake([POKEDATA_ENDPOINT => Http::sequence()->pushFailedConnection()->push([pokedataRow()])]);

    expect(upcomingFromPokedata())->toHaveCount(1);
    Http::assertSentCount(2);
});

it('throws when pokedata keeps failing', function () {
    Sleep::fake();
    Http::fake([POKEDATA_ENDPOINT => Http::response('Server error', 500)]);

    expect(fn () => upcomingFromPokedata())->toThrow(RequestException::class);
    Http::assertSentCount(2);
});

it('does not try again after a client error, which would not change', function () {
    Sleep::fake();
    Http::fake([POKEDATA_ENDPOINT => Http::response('Not found', 404)]);

    expect(fn () => upcomingFromPokedata())->toThrow(RequestException::class);
    Http::assertSentCount(1);
});

it('refuses a response that is not a list of events', function (string $body) {
    Http::fake([POKEDATA_ENDPOINT => Http::response($body)]);

    upcomingFromPokedata();
})->with([
    'an HTML page' => ['<html><body>Maintenance</body></html>'],
    'a JSON object' => ['{"error":"maintenance"}'],
])->throws(UnexpectedValueException::class);

it('imports a row without cost, state or coordinates', function () {
    $row = pokedataRow();
    unset($row['cost'], $row['state'], $row['latitude'], $row['longitude']);
    Http::fake([POKEDATA_ENDPOINT => Http::response([$row])]);

    expect(upcomingFromPokedata()[0])
        ->costCents->toBeNull()
        ->district->toBeNull()
        ->latitude->toBeNull()
        ->longitude->toBeNull();
});

it('reads the entry fee as cents, and an unreadable one as unknown', function (string $cost, ?int $cents) {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow(['cost' => $cost])])]);

    expect(upcomingFromPokedata()[0]->costCents)->toBe($cents);
})->with([
    'euro sign after' => ['5€', 500],
    'decimal point' => ['6.5', 650],
    'decimal comma' => ['6,5', 650],
    'two decimals' => ['7.50', 750],
    'word euros' => ['7 euros', 700],
    'EUR' => ['5 EUR', 500],
    'euro sign before' => ['€10', 1000],
    'free' => ['0', 0],
    'empty' => ['', null],
    'words' => ['grátis', null],
    'a range' => ['5 a 10€', null],
]);

it('restores the district\'s accents, and leaves an unknown one empty', function (string $state, ?string $district) {
    Http::fake([POKEDATA_ENDPOINT => Http::response([pokedataRow(['state' => $state])])]);

    expect(upcomingFromPokedata()[0]->district)->toBe($district);
})->with([
    'Setúbal' => ['Setubal', 'Setúbal'],
    'Santarém' => ['Santarem', 'Santarém'],
    'Évora' => ['Evora', 'Évora'],
    'already accented' => ['Bragança', 'Bragança'],
    'English name' => ['Lisbon', 'Lisboa'],
    'unknown' => ['Nowhere', null],
]);

it('reads the coordinates as numbers, and empty ones as missing', function () {
    Http::fake([POKEDATA_ENDPOINT => Http::response([
        pokedataRow(),
        pokedataRow(['latitude' => '', 'longitude' => '']),
    ])]);

    [$withCoordinates, $without] = upcomingFromPokedata();

    expect($withCoordinates)->latitude->toBe(37.0746)->longitude->toBe(-7.97926)
        ->and($without)->latitude->toBeNull()->longitude->toBeNull();
});

it('reads every district and entry fee in the real response', function () {
    Http::fake([POKEDATA_ENDPOINT => Http::response(
        file_get_contents(base_path('tests/Fixtures/pokedata/pt-tcg-upcoming-2026-11-18.json')),
    )]);

    $events = collect(upcomingFromPokedata());

    expect($events->whereNull('district'))->toBeEmpty()
        ->and($events->whereNotNull('costCents'))->toHaveCount(82); // 91 costs in all, 82 on the TCG events kept
});

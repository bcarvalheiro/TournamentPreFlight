<?php

use Illuminate\Support\Facades\Http;

/*
 * pokedata.ovh in tests (M10): the one endpoint the importer calls, a minimal
 * event row, and the real responses saved in tests/Fixtures/pokedata.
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
 * A saved pokedata response, unedited (docs/pokedata.md, "Requests made").
 */
function pokedataFixture(string $date = '2026-11-18'): string
{
    return file_get_contents(base_path("tests/Fixtures/pokedata/pt-tcg-upcoming-{$date}.json")) ?: '';
}

/**
 * Answer the pokedata endpoint with these rows, or a saved response.
 *
 * @param  list<array<string, string>>|string  $body
 */
function fakePokedata(array|string $body): void
{
    Http::fake([POKEDATA_ENDPOINT => Http::response($body)]);
}

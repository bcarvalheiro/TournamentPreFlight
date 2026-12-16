<?php

namespace App\Services;

use App\Contracts\EventSource;
use App\Data\Import\ImportedEvent;
use App\Enums\EventSourceKey;
use App\Enums\EventType;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

/**
 * Reads pokedata.ovh (request and filter contracts in docs/pokedata.md).
 */
final class PokedataClient implements EventSource
{
    /**
     * Portugal's 18 districts, Madeira and Açores, keyed by the unaccented
     * lower-case name; pokedata's `state` drops accents and is not standardised.
     */
    private const array DISTRICTS = [
        'aveiro' => 'Aveiro',
        'beja' => 'Beja',
        'braga' => 'Braga',
        'braganca' => 'Bragança',
        'castelo branco' => 'Castelo Branco',
        'coimbra' => 'Coimbra',
        'evora' => 'Évora',
        'faro' => 'Faro',
        'guarda' => 'Guarda',
        'leiria' => 'Leiria',
        'lisboa' => 'Lisboa',
        'portalegre' => 'Portalegre',
        'porto' => 'Porto',
        'santarem' => 'Santarém',
        'setubal' => 'Setúbal',
        'viana do castelo' => 'Viana do Castelo',
        'vila real' => 'Vila Real',
        'viseu' => 'Viseu',
        'madeira' => 'Madeira',
        'acores' => 'Açores',
        // English names, seen on the pokedata website (docs/pokedata.md, Oddities)
        'lisbon' => 'Lisboa',
        'azores' => 'Açores',
    ];

    public function key(): EventSourceKey
    {
        return EventSourceKey::Pokedata;
    }

    /**
     * One request for every Portuguese event ahead. A bare `_tcg` still returns
     * video game and GO events, so the response is filtered here.
     *
     * @return list<ImportedEvent>
     */
    public function upcoming(): array
    {
        $rows = Http::acceptJson()
            ->timeout(10)
            // One more try after 500 ms, only when it can help: no connection, or a 5xx.
            ->retry(2, 500, fn (Throwable $exception): bool => $exception instanceof ConnectionException
                || ($exception instanceof RequestException && $exception->response->serverError()))
            ->get(config('services.pokedata.url').'/_tcg/_country/PT')
            ->throw()
            ->json();

        // Not a JSON list (an HTML error page, an object): refuse it, so the sync
        // aborts instead of importing nothing or half of it.
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new UnexpectedValueException('pokedata did not send a list of events, got: '.get_debug_type($rows));
        }

        /** @var list<array<string, string>> $rows */

        // array_values keeps it a list once the dropped (null) rows are filtered out.
        return array_values(array_filter(
            array_map(fn (array $row): ?ImportedEvent => $this->toImportedEvent($row), $rows),
        ));
    }

    /**
     * @param  array<string, string>  $row
     */
    private function toImportedEvent(array $row): ?ImportedEvent
    {
        $type = $this->typeOf($row);

        if ($type === null) {
            return null;
        }

        $displayId = $this->displayIdOf($row['pokemon_url']);

        return new ImportedEvent(
            guid: $row['guid'],
            type: $type,
            title: $row['name'] !== '' ? $row['name'] : null,
            startsAt: CarbonImmutable::createFromFormat('Y-m-d H:i:s', $row['when'], 'Europe/Lisbon')->utc(),
            officialUrl: $displayId !== null ? $row['pokemon_url'] : null,
            displayId: $displayId,
            shopName: $row['shop'],
            shopAddress: $row['street_address'],
            city: $row['city'],
            leagueId: $row['league'],
            costCents: $this->costCentsOf($row['cost'] ?? ''),
            district: self::DISTRICTS[Str::lower(Str::ascii(trim($row['state'] ?? '')))] ?? null,
            latitude: $this->coordinateOf($row['latitude'] ?? ''),
            longitude: $this->coordinateOf($row['longitude'] ?? ''),
        );
    }

    /**
     * The free-text entry fee in euro cents: "5€", "6.5", "6,5", "7 euros", "5 EUR",
     * "€10". Anything else ("grátis", "5 a 10€") is unknown, never a guess.
     */
    private function costCentsOf(string $cost): ?int
    {
        if (preg_match('/^€?\s*(\d+)(?:[.,](\d{1,2}))?\s*(?:€|eur|euros?)?$/iu', trim($cost), $match) !== 1) {
            return null;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0');
    }

    /**
     * pokedata sends coordinates as strings; an empty one is missing, not 0.
     */
    private function coordinateOf(string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * TCG only: `product` exists on cups and challenges alone, and is the one
     * thing that tells a TCG cup from a video game or GO cup. Anything else is dropped.
     *
     * @param  array<string, string>  $row
     */
    private function typeOf(array $row): ?EventType
    {
        $isTcg = ($row['product'] ?? null) === 'tcg';

        return match (true) {
            $row['type'] === 'nonpremier TCG' => EventType::Casual,
            $row['type'] === 'League Challenge' && $isTcg => EventType::Challenge,
            $row['type'] === 'League Cup' && $isTcg => EventType::Cup,
            default => null,
        };
    }

    /**
     * The official tournament ID ending an event-specific URL ("…/26-11-001729/").
     * The generic locator page ("…/play-pokemon-tournaments//") has none.
     */
    private function displayIdOf(string $url): ?string
    {
        return preg_match('~/(\d{2}-\d{2}-\d+)/$~', $url, $match) === 1 ? $match[1] : null;
    }
}

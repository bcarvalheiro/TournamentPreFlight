<?php

namespace App\Data\Import;

use App\Enums\EventType;
use Carbon\CarbonImmutable;

/**
 * One event as an EventSource reports it, in no source's own format
 * (field facts for pokedata in docs/pokedata.md, "Field mapping").
 * No end time: sources have none; the Event model estimates it by type.
 * costCents: the entry fee in euro cents, 0 free, null unknown. district: one of
 * Portugal's 18 districts, Madeira or Açores, accented; null when unknown.
 */
final readonly class ImportedEvent
{
    public function __construct(
        public string $guid,
        public EventType $type,
        public ?string $title,
        public CarbonImmutable $startsAt,
        public ?string $officialUrl,
        public ?string $displayId,
        public string $shopName,
        public string $shopAddress,
        public string $city,
        public string $leagueId,
        public ?int $costCents,
        public ?string $district,
        public ?float $latitude,
        public ?float $longitude,
    ) {}
}

<?php

namespace App\Contracts;

use App\Data\Import\ImportedEvent;
use App\Enums\EventSourceKey;

/**
 * Where the nightly sync gets its events (M10). Each source maps its own format
 * to ImportedEvent; SyncEvents knows only this contract, so a new source is a new
 * class and one binding in AppServiceProvider (Bruno, 26 Nov 2026).
 */
interface EventSource
{
    /**
     * Which source this is: written to events.source and import_runs.source.
     */
    public function key(): EventSourceKey;

    /**
     * Every upcoming TCG event the source lists for Portugal.
     *
     * @return list<ImportedEvent>
     *
     * @throws \Throwable when the source cannot be read, so the sync aborts instead of
     *                    seeing an empty list
     */
    public function upcoming(): array;
}

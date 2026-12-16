<?php

namespace App\Data\Import;

/**
 * What one sync run did, in counts (M10): printed by `events:sync` and
 * stored on its import_runs row. An aborted run changed nothing and says why.
 */
final readonly class SyncReport
{
    public function __construct(
        public int $created,
        public int $updated,
        public int $unchanged,
        public int $flagged,
        public ?string $abortedBecause = null,
    ) {}
}

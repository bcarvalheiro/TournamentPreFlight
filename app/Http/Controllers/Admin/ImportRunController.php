<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ImportRun;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The nightly sync's runs, for admins (M10, architecture.md "Admin").
 * Import runs hold no player data, so no Data class: the shape is built here.
 */
class ImportRunController extends Controller
{
    /**
     * The last 60 runs (about two months of nights), newest first.
     */
    public function index(): Response
    {
        return Inertia::render('admin/import-runs', [
            'runs' => ImportRun::query()->latest('id')->limit(60)->get()
                ->map(fn (ImportRun $run): array => [
                    'id' => $run->id,
                    'source' => $run->source,
                    'status' => $run->status,
                    'startedAt' => $run->started_at->toIso8601String(),
                    'finishedAt' => $run->finished_at->toIso8601String(),
                    'created' => $run->events_created,
                    'updated' => $run->events_updated,
                    'unchanged' => $run->events_unchanged,
                    'flagged' => $run->events_flagged,
                    'error' => $run->error,
                ]),
        ]);
    }
}

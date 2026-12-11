<?php

use App\Models\ImportRun;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The admin page listing the nightly sync's runs (M10, architecture.md
 * "Admin"). Behind the `admin` Gate: only accounts with is_admin open it.
 */

it('lets only admins open the import runs', function (?Closure $viewer, int $expected) {
    if ($viewer !== null) {
        $this->actingAs($viewer());
    }

    $response = $this->get(route('admin.import-runs.index'))->assertStatus($expected);

    if ($expected === 302) {
        $response->assertRedirect(route('login'));
    }
})->with([
    'guest' => [null, 302],
    'another user' => [fn () => User::factory()->create(), 403],
    'an admin' => [fn () => User::factory()->create(['is_admin' => true]), 200],
]);

it('lists the runs newest first with their counts and an aborted run\'s reason', function () {
    $ok = ImportRun::factory()->create([
        'events_created' => 3, 'events_updated' => 2, 'events_unchanged' => 800, 'events_flagged' => 1,
    ]);
    $aborted = ImportRun::factory()->create([
        'status' => 'aborted', 'error' => 'pokedata sent no events',
        'events_created' => 0, 'events_updated' => 0, 'events_unchanged' => 0,
    ]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->get(route('admin.import-runs.index'))->assertInertia(fn (Assert $page) => $page
        ->component('admin/import-runs')
        ->has('runs', 2)
        ->has('runs.0', fn (Assert $run) => $run
            ->where('id', $aborted->id)
            ->where('status', 'aborted')
            ->where('error', 'pokedata sent no events')
            ->etc())
        ->has('runs.1', fn (Assert $run) => $run
            ->where('id', $ok->id)
            ->where('source', 'pokedata')
            ->where('status', 'ok')
            ->where('startedAt', $ok->started_at->toIso8601String())
            ->where('finishedAt', $ok->finished_at->toIso8601String())
            ->where('created', 3)
            ->where('updated', 2)
            ->where('unchanged', 800)
            ->where('flagged', 1)
            ->where('error', null)));
});

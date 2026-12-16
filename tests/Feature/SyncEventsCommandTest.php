<?php

use App\Models\Event;
use App\Models\ImportRun;
use App\Models\Shop;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;

/*
 * `php artisan events:sync {--dry-run}` (M10, AC7) and its nightly schedule.
 */

it('runs the sync and prints what it did', function () {
    fakePokedata(pokedataFixture());

    $this->artisan('events:sync')
        ->expectsTable(['Created', 'Updated', 'Unchanged', 'Flagged'], [[816, 0, 0, 0]])
        ->assertSuccessful();

    expect(Event::count())->toBe(816);
});

it('reports the same counts on a dry run and writes nothing', function () {
    fakePokedata(pokedataFixture());

    $this->artisan('events:sync', ['--dry-run' => true])
        ->expectsTable(['Created', 'Updated', 'Unchanged', 'Flagged'], [[816, 0, 0, 0]])
        ->expectsOutputToContain('Dry run: nothing was written.')
        ->assertSuccessful();

    expect(Event::count())->toBe(0)
        ->and(Shop::count())->toBe(0)
        ->and(ImportRun::count())->toBe(0);
});

it('prints the reason and fails when the sync aborts', function () {
    fakePokedata([]);

    $this->artisan('events:sync')
        ->expectsOutputToContain('Aborted: pokedata sent no events')
        ->assertFailed();
});

it('runs every night at 03:30 Lisbon time, one run at a time on one server', function () {
    /*
     * The docs do not describe testing a schedule; each task's settings are public
     * properties of the framework's ManagesAttributes trait (decisions.md, 26 Nov).
     */
    $task = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'events:sync'));

    expect($task)->not->toBeNull()
        ->expression->toBe('30 3 * * *')
        ->timezone->toBe('Europe/Lisbon')
        ->withoutOverlapping->toBeTrue()
        ->onOneServer->toBeTrue();
});

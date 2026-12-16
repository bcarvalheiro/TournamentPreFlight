<?php

use App\Models\PlayerProfile;
use App\Models\User;
use App\Notifications\ChildAgedOut;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Notification;

/*
 * `php artisan profiles:refresh-children` (M10 Slice 10). `is_child` is computed
 * on save, so it goes stale on 1 January (decisions.md, M04 review). The yearly
 * run turns it off for trainers who aged out and tells their parent how to give
 * them their own account; the trainer stays until the parent deletes it.
 */

/** A child trainer born in this year, on this account, with the account's consent. */
function childBornIn(int $year, User $account, string $name): PlayerProfile
{
    return PlayerProfile::factory()->child()->for($account)->create(['birth_year' => $year, 'name' => $name]);
}

it('turns off is_child for trainers who aged out and emails their parent once', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 12:00', 'Europe/Lisbon'));
    [$parent, $otherParent] = User::factory()->count(2)->create();
    $ana = childBornIn(2013, $parent, 'Ana'); // 13 in 2026: a child; 14 in 2027: not
    $tiago = childBornIn(2013, $parent, 'Tiago');
    $rita = childBornIn(2016, $parent, 'Rita');
    $otherChild = childBornIn(2016, $otherParent, 'Rui');

    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:05', 'Europe/Lisbon'));

    $this->artisan('profiles:refresh-children')
        ->expectsOutputToContain('Aged out: 2')
        ->assertSuccessful();

    expect($ana->fresh())->is_child->toBeFalse()->consent_given_at->not->toBeNull()
        ->and($tiago->fresh()->is_child)->toBeFalse()
        ->and($rita->fresh()->is_child)->toBeTrue()
        ->and($otherChild->fresh()->is_child)->toBeTrue();

    Notification::assertSentToTimes($parent, ChildAgedOut::class, 1);
    Notification::assertSentTo($parent, ChildAgedOut::class, fn (ChildAgedOut $mail): bool => $mail->profiles->pluck('name')->all() === ['Ana', 'Tiago']);
    Notification::assertNotSentTo($otherParent, ChildAgedOut::class);
});

it('sends nothing when run again', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 12:00', 'Europe/Lisbon'));
    $parent = User::factory()->create();
    childBornIn(2013, $parent, 'Ana');
    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:05', 'Europe/Lisbon'));

    $this->artisan('profiles:refresh-children')->assertSuccessful();
    $this->artisan('profiles:refresh-children')->expectsOutputToContain('Aged out: 0')->assertSuccessful();

    Notification::assertSentToTimes($parent, ChildAgedOut::class, 1);
});

it('tells the parent how to give their trainers their own account', function () {
    $parent = User::factory()->create();
    $trainers = new Collection([childBornIn(2016, $parent, 'Ana'), childBornIn(2016, $parent, 'Tiago')]);

    $mail = (new ChildAgedOut($trainers))->toMail($parent);
    $text = implode(' ', [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);

    expect($mail->subject)->toBe('Ana and Tiago can now have their own accounts')
        ->and($text)
        ->toContain('delete them from your trainers')
        ->toContain('they sign up and add themselves')
        ->toContain('keep them on your account')
        ->not->toMatch('/\d{4}/') // no birth year, no Pokemon Player ID
        ->and($mail->actionUrl)->toBe(route('profiles.index'));
});

it('keeps the children\'s names out of the queue', function () {
    // A queued notification is stored as text in the jobs table (and failed_jobs);
    // models are stored as ids only and read again when the mail is sent.
    $parent = User::factory()->create();
    $trainers = new Collection([childBornIn(2016, $parent, 'Zzleak Ana')]);

    expect(serialize(new ChildAgedOut($trainers)))->not->toContain('Zzleak');
});

it('runs every 1 January at 00:05 Lisbon time, on one server', function () {
    // As in SyncEventsCommandTest: each task's settings are public properties (decisions.md, 26 Nov).
    $task = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledTask $task): bool => str_contains((string) $task->command, 'profiles:refresh-children'));

    expect($task)->not->toBeNull()
        ->expression->toBe('5 0 1 1 *')
        ->timezone->toBe('Europe/Lisbon')
        ->onOneServer->toBeTrue();
});

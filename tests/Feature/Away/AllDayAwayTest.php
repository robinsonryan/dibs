<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Closure;
use RobinsonRyan\Dibs\Actions\UpdateUnavailability;
use RobinsonRyan\Dibs\Data\UnavailabilitySpec;
use RobinsonRyan\Dibs\Data\WindowSpec;
use RobinsonRyan\Dibs\Enums\UnavailabilityKind;
use RobinsonRyan\Dibs\Exceptions\InvalidUnavailability;
use RobinsonRyan\Dibs\Models\Unavailability;
use RuntimeException;

/**
 * The whole-day away is refused for that reason and no other — the shape
 * `UnavailabilityTest` settled on, taking a closure because a static
 * constructor refuses before there is a spec anybody could hand on.
 */
function refusesWholeDay(Closure $build, string $reason): void
{
    try {
        $build();
    } catch (InvalidUnavailability $invalid) {
        expect($invalid->reason)->toBe($reason);

        return;
    }

    throw new RuntimeException('Expected the whole-day away to be refused for '.$reason.'.');
}

/**
 * A whole day off, as a person means it: "I am out Monday to Friday" — not
 * midnight instants the caller fabricated, which read back as
 * "12:00 AM – 12:00 AM" and lose an hour twice a year.
 */
it('records whole days as a span from the first midnight to the one after the last day', function (): void {
    $bishop = user('Bishop');

    $away = markAway(UnavailabilitySpec::allDay(
        $bishop,
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        CarbonImmutable::parse('2026-04-08', 'America/Denver'),
        'America/Denver',
        label: 'Youth conference',
    ));

    expect($away->isAllDay())->toBeTrue()
        ->and($away->kind)->toBe(UnavailabilityKind::Once)
        ->and($away->windows)->toHaveCount(0)
        ->and($away->timezone)->toBe('America/Denver')
        ->and($away->label)->toBe('Youth conference')
        ->and($away->starts_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-06T00:00:00-06:00')
        ->and($away->ends_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-09T00:00:00-06:00');
});

it('keeps a whole day whole on the day the clocks go forward', function (): void {
    // 8 March 2026 in Denver is 23 hours long. A caller fabricating
    // "midnight to midnight" as instants would take 24 and cover an hour of
    // the ninth.
    $away = markAway(UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-03-08', 'America/Denver'),
        CarbonImmutable::parse('2026-03-08', 'America/Denver'),
        'America/Denver',
    ));

    expect($away->isAllDay())->toBeTrue()
        ->and($away->starts_at->diffInHours($away->ends_at))->toBe(23.0)
        ->and($away->starts_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-03-08T00:00:00-07:00')
        ->and($away->ends_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-03-09T00:00:00-06:00');
});

it('keeps a whole day whole on the day the clocks go back', function (): void {
    // 1 November 2026 in Denver is 25 hours long.
    $away = markAway(UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-11-01', 'America/Denver'),
        CarbonImmutable::parse('2026-11-01', 'America/Denver'),
        'America/Denver',
    ));

    expect($away->isAllDay())->toBeTrue()
        ->and($away->starts_at->diffInHours($away->ends_at))->toBe(25.0);
});

it('takes the whole of the last day it names, and nothing of the day after', function (): void {
    $away = markAway(UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        CarbonImmutable::parse('2026-04-07', 'America/Denver'),
        'America/Denver',
    ));

    $halfHourFrom = fn (string $at): bool => $away->covers(
        CarbonImmutable::parse($at, 'America/Denver'),
        CarbonImmutable::parse($at, 'America/Denver')->addMinutes(30),
    );

    expect($halfHourFrom('2026-04-06 00:00:00'))->toBeTrue()
        ->and($halfHourFrom('2026-04-07 23:30:00'))->toBeTrue()
        ->and($halfHourFrom('2026-04-08 00:00:00'))->toBeFalse()
        ->and($halfHourFrom('2026-04-05 23:30:00'))->toBeFalse();
});

it('reads the days on the away’s own clock, not the caller’s', function (): void {
    // 7 pm UTC on the sixth is still the fifth in Denver, and that is the day
    // the person means.
    $away = markAway(UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-04-06 01:00:00', 'UTC'),
        CarbonImmutable::parse('2026-04-06 01:00:00', 'UTC'),
        'America/Denver',
    ));

    expect($away->starts_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-05T00:00:00-06:00')
        ->and($away->ends_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-06T00:00:00-06:00');
});

it('refuses whole days that end before the day they start', function (): void {
    refusesWholeDay(fn (): UnavailabilitySpec => UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-04-08', 'America/Denver'),
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        'America/Denver',
    ), InvalidUnavailability::ALL_DAY_INVERTED);
});

it('takes the two ends of one day either way round, because a day is not an instant', function (): void {
    $away = markAway(UnavailabilitySpec::allDay(
        user('Bishop'),
        CarbonImmutable::parse('2026-04-06 23:00:00', 'America/Denver'),
        CarbonImmutable::parse('2026-04-06 01:00:00', 'America/Denver'),
        'America/Denver',
    ));

    expect($away->starts_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-06T00:00:00-06:00')
        ->and($away->ends_at->setTimezone('America/Denver')->toIso8601String())->toBe('2026-04-07T00:00:00-06:00');
});

it('records a standing whole-day rule as one window a weekday, midnight to midnight', function (): void {
    $bishop = user('Bishop');

    $away = markAway(UnavailabilitySpec::allDayWeekly(
        $bishop,
        [1, 2, 3, 4, 5],
        CarbonImmutable::parse('2026-03-01', 'UTC'),
        CarbonImmutable::parse('2026-06-01', 'America/Denver'),
        'America/Denver',
        label: 'Weekday job',
    ));

    expect($away->isAllDay())->toBeTrue()
        ->and($away->kind)->toBe(UnavailabilityKind::Weekly)
        ->and($away->starts_at)->toBeNull()
        ->and($away->windows)->toHaveCount(5)
        ->and($away->windows->pluck('weekday')->sort()->values()->all())->toBe([1, 2, 3, 4, 5])
        ->and($away->windows->pluck('starts_at_minutes')->unique()->all())->toBe([0])
        ->and($away->windows->pluck('ends_at_minutes')->unique()->all())->toBe([1440]);
});

it('covers every hour of a weekday the standing whole-day rule names', function (): void {
    $away = markAway(UnavailabilitySpec::allDayWeekly(
        user('Bishop'),
        [1],
        CarbonImmutable::parse('2026-03-01', 'UTC'),
        null,
        'America/Denver',
    ));

    $halfHourFrom = fn (string $at): bool => $away->covers(
        CarbonImmutable::parse($at, 'America/Denver'),
        CarbonImmutable::parse($at, 'America/Denver')->addMinutes(30),
    );

    // Monday 6 April, from its first minute to its last.
    expect($halfHourFrom('2026-04-06 00:00:00'))->toBeTrue()
        ->and($halfHourFrom('2026-04-06 12:00:00'))->toBeTrue()
        ->and($halfHourFrom('2026-04-06 23:30:00'))->toBeTrue()
        ->and($halfHourFrom('2026-04-07 00:00:00'))->toBeFalse()
        ->and($halfHourFrom('2026-04-05 23:30:00'))->toBeFalse();
});

it('refuses a standing whole-day rule that names no weekday', function (): void {
    refusesWholeDay(fn (): UnavailabilitySpec => UnavailabilitySpec::allDayWeekly(
        user('Bishop'),
        [],
        CarbonImmutable::parse('2026-03-01', 'UTC'),
        null,
        'America/Denver',
    ), InvalidUnavailability::WINDOWS_REQUIRED);
});

it('refuses a standing whole-day rule on a day that is not a weekday', function (): void {
    refusesWholeDay(fn (): UnavailabilitySpec => UnavailabilitySpec::allDayWeekly(
        user('Bishop'),
        [1, 7],
        CarbonImmutable::parse('2026-03-01', 'UTC'),
        null,
        'America/Denver',
    ), InvalidUnavailability::WINDOWS_BOUNDS);
});

it('takes a window ending at midnight, and refuses the minute past it', function (): void {
    $away = markAway(weeklySpec(user('Bishop'), [new WindowSpec(0, 0, 1440)]));

    expect($away->windows->first()?->ends_at_minutes)->toBe(1440);

    refusesWholeDay(fn (): Unavailability => markAway(weeklySpec(user('Counselor'), [new WindowSpec(0, 0, 1441)])), InvalidUnavailability::WINDOWS_BOUNDS);
});

it('refuses a hand-built whole-day away whose span is not midnight on its own clock', function (): void {
    $spec = new UnavailabilitySpec(
        scope: user('Bishop'),
        kind: UnavailabilityKind::Once,
        startsAt: CarbonImmutable::parse('2026-04-06 09:00:00', 'America/Denver'),
        endsAt: CarbonImmutable::parse('2026-04-07 00:00:00', 'America/Denver'),
        timezone: 'America/Denver',
        startsOn: null,
        endsOn: null,
        windows: [],
        allDay: true,
    );

    refusesWholeDay(fn (): Unavailability => markAway($spec), InvalidUnavailability::ALL_DAY_MISALIGNED);
});

it('refuses a hand-built whole-day away aligned to somebody else’s midnight', function (): void {
    $spec = new UnavailabilitySpec(
        scope: user('Bishop'),
        kind: UnavailabilityKind::Once,
        startsAt: CarbonImmutable::parse('2026-04-06 00:00:00', 'UTC'),
        endsAt: CarbonImmutable::parse('2026-04-07 00:00:00', 'UTC'),
        timezone: 'America/Denver',
        startsOn: null,
        endsOn: null,
        windows: [],
        allDay: true,
    );

    refusesWholeDay(fn (): Unavailability => markAway($spec), InvalidUnavailability::ALL_DAY_MISALIGNED);
});

it('stops being a whole day when it is edited into ordinary hours', function (): void {
    $bishop = user('Bishop');
    $away = markAway(UnavailabilitySpec::allDay(
        $bishop,
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        'America/Denver',
    ));

    $edited = (new UpdateUnavailability)($away, onceSpec($bishop));

    expect($edited->isAllDay())->toBeFalse()
        ->and($edited->fresh()?->isAllDay())->toBeFalse();
});

it('becomes a whole day when an ordinary away is edited into one', function (): void {
    $bishop = user('Bishop');
    $away = markAway(onceSpec($bishop));

    $edited = (new UpdateUnavailability)($away, UnavailabilitySpec::allDay(
        $bishop,
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        CarbonImmutable::parse('2026-04-06', 'America/Denver'),
        'America/Denver',
    ));

    expect($edited->isAllDay())->toBeTrue()
        ->and($edited->fresh()?->isAllDay())->toBeTrue();
});

it('is not a whole day unless it was recorded as one', function (): void {
    expect(markAway(onceSpec(user('Bishop')))->isAllDay())->toBeFalse()
        ->and(markAway(weeklySpec(user('Counselor')))->isAllDay())->toBeFalse();
});

it('refuses a hand-built standing whole-day rule whose windows are only part of the day', function (): void {
    $spec = new UnavailabilitySpec(
        scope: user('Bishop'),
        kind: UnavailabilityKind::Weekly,
        startsAt: null,
        endsAt: null,
        timezone: 'America/Denver',
        startsOn: CarbonImmutable::parse('2026-03-01', 'UTC'),
        endsOn: null,
        windows: [new WindowSpec(1, 0, 1440), new WindowSpec(2, 9 * 60, 17 * 60)],
        allDay: true,
    );

    refusesWholeDay(fn (): Unavailability => markAway($spec), InvalidUnavailability::ALL_DAY_MISALIGNED);
});

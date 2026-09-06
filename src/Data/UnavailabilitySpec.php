<?php

declare(strict_types=1);

namespace RobinsonRyan\Dibs\Data;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use RobinsonRyan\Dibs\Enums\UnavailabilityKind;
use RobinsonRyan\Dibs\Exceptions\InvalidUnavailability;
use RobinsonRyan\Dibs\Support\SeriesClock;

/**
 * A whole away, as the caller means it: whose time it is, which shape it takes,
 * when, and on which clock. `CreateUnavailability` and `UpdateUnavailability`
 * take nothing else.
 *
 * `ensureValid()` enforces only what is true of *any* consumer's away — the
 * shape has to be coherent and it has to say when. Rules that belong to a
 * domain (church hours are 6 am to 10 pm, a one-off may not start in the past,
 * a label is 40 characters) stay with the consumer, which is also the only
 * place that can phrase the refusal for a person to read.
 */
final readonly class UnavailabilitySpec
{
    /**
     * Midnight to midnight, as minutes from the start of the day: the end is
     * exclusive, so a whole day ends at 1440 and nothing may go past it.
     */
    private const MINUTES_IN_A_DAY = 1440;

    /**
     * @param  list<WindowSpec>  $windows  weekday windows; a standing away only
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public Model $scope,
        public UnavailabilityKind $kind,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
        public string $timezone,
        public ?CarbonImmutable $startsOn,
        public ?CarbonImmutable $endsOn,
        public array $windows,
        public ?string $label = null,
        public array $meta = [],
        public bool $allDay = false,
    ) {}

    /**
     * Whole days off, as a person means them: from local midnight on `$from` to
     * local midnight on the day after `$until`, on `$timezone`. The end is
     * exclusive, like every other span here, so a single day is the day and not
     * a minute of the next one — and because the days are cut on their own
     * clock, the day the clocks go forward is 23 hours and the day they go back
     * is 25, which midnight instants fabricated by a caller never are.
     *
     * Both arguments are read **as instants on `$timezone`**, and it is the day
     * each one falls on there that is taken — so a caller naming a day should
     * write it on the away's own clock, because midnight UTC is the day before
     * in Denver.
     *
     * @param  array<string, mixed>  $meta
     *
     * @throws InvalidUnavailability
     */
    public static function allDay(
        Model $scope,
        CarbonImmutable $from,
        CarbonImmutable $until,
        string $timezone,
        ?string $label = null,
        array $meta = [],
    ): self {
        self::ensureTimezoneIsKnown($timezone);

        $first = SeriesClock::localDate($from, $timezone);
        $last = SeriesClock::localDate($until, $timezone);

        if ($last->lessThan($first)) {
            throw InvalidUnavailability::because(InvalidUnavailability::ALL_DAY_INVERTED, 'A whole-day away must not end on a day before the one it starts on.');
        }

        return new self(
            scope: $scope,
            kind: UnavailabilityKind::Once,
            startsAt: SeriesClock::instantOn($first, 0, $timezone),
            endsAt: SeriesClock::instantOn($last->addDay(), 0, $timezone),
            timezone: $timezone,
            startsOn: null,
            endsOn: null,
            windows: [],
            label: $label,
            meta: $meta,
            allDay: true,
        );
    }

    /**
     * A standing whole-day rule: every one of `$weekdays` off entirely, between
     * `$startsOn` and `$endsOn` on `$timezone`. One window a weekday, from
     * midnight to midnight — 0 to 1440 minutes, the exclusive end of the day.
     *
     * @param  list<int>  $weekdays  0 (Sunday) … 6 (Saturday)
     * @param  array<string, mixed>  $meta
     *
     * @throws InvalidUnavailability
     */
    public static function allDayWeekly(
        Model $scope,
        array $weekdays,
        CarbonImmutable $startsOn,
        ?CarbonImmutable $endsOn,
        string $timezone,
        ?string $label = null,
        array $meta = [],
    ): self {
        self::ensureTimezoneIsKnown($timezone);

        if ($weekdays === []) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_REQUIRED, 'A standing whole-day away needs at least one weekday.');
        }

        foreach ($weekdays as $weekday) {
            if ($weekday < 0 || $weekday > 6) {
                throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_BOUNDS, 'A window must fall on a weekday from 0 (Sunday) to 6.');
            }
        }

        return new self(
            scope: $scope,
            kind: UnavailabilityKind::Weekly,
            startsAt: null,
            endsAt: null,
            timezone: $timezone,
            startsOn: $startsOn,
            endsOn: $endsOn,
            windows: array_map(
                static fn (int $weekday): WindowSpec => new WindowSpec($weekday, 0, self::MINUTES_IN_A_DAY),
                $weekdays,
            ),
            label: $label,
            meta: $meta,
            allDay: true,
        );
    }

    /**
     * @throws InvalidUnavailability
     */
    public function ensureValid(): void
    {
        $this->ensureTimezoneExists();

        if ($this->kind === UnavailabilityKind::Once) {
            $this->ensureSpanIsCoherent();
            $this->ensureWholeDaysAreWhole();

            return;
        }

        $this->ensureStandingRuleIsCoherent();
        $this->ensureWholeDaysAreWhole();
    }

    /**
     * A one-off is its span and nothing else: both instants, in order, and no
     * weekday windows behind them — a row carrying both would read one way and
     * behave another.
     *
     * @throws InvalidUnavailability
     */
    private function ensureSpanIsCoherent(): void
    {
        if (! $this->startsAt instanceof CarbonImmutable || ! $this->endsAt instanceof CarbonImmutable) {
            throw InvalidUnavailability::because(InvalidUnavailability::SPAN_REQUIRED, 'A one-off away must say when it starts and when it ends.');
        }

        if ($this->endsAt->lessThanOrEqualTo($this->startsAt)) {
            throw InvalidUnavailability::because(InvalidUnavailability::SPAN_INVERTED, 'A one-off away must end after it starts.');
        }

        if ($this->windows !== []) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_FORBIDDEN, 'Only a standing away may carry weekday windows.');
        }
    }

    /**
     * A standing away is its windows and the dates it runs between: at least
     * one window, each inside its own day, a date to start on, and an end that
     * is not before it. Two windows on one weekday are allowed and simply mean
     * two stretches of that day; they do not have to leave room for anything
     * between them, because an away opens no times.
     *
     * @throws InvalidUnavailability
     */
    private function ensureStandingRuleIsCoherent(): void
    {
        if ($this->windows === []) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_REQUIRED, 'A standing away needs at least one window.');
        }

        if ($this->startsAt instanceof CarbonImmutable || $this->endsAt instanceof CarbonImmutable) {
            throw InvalidUnavailability::because(InvalidUnavailability::SPAN_FORBIDDEN, 'Only a one-off away may carry a span.');
        }

        if (! $this->startsOn instanceof CarbonImmutable) {
            throw InvalidUnavailability::because(InvalidUnavailability::STARTS_ON_REQUIRED, 'A standing away must say which day it starts on.');
        }

        if ($this->endsOn instanceof CarbonImmutable && $this->endsOn->lessThan($this->startsOn)) {
            throw InvalidUnavailability::because(InvalidUnavailability::ENDS_BEFORE_STARTS, 'A standing away must not end before the day it starts.');
        }

        foreach ($this->windows as $window) {
            $this->ensureWindowIsInsideItsDay($window);
        }
    }

    /**
     * An away that says it is whole days has to be whole days. `allDay()` and
     * `allDayWeekly()` are the sanctioned way to build one and cannot produce
     * anything else; this keeps a hand-built spec honest, because the flag is
     * what a consumer shows and a half-day carrying it would read as a lie.
     *
     * @throws InvalidUnavailability
     */
    private function ensureWholeDaysAreWhole(): void
    {
        if (! $this->allDay) {
            return;
        }

        foreach ($this->windows as $window) {
            if ($window->startsAtMinutes !== 0 || $window->endsAtMinutes !== self::MINUTES_IN_A_DAY) {
                throw InvalidUnavailability::because(InvalidUnavailability::ALL_DAY_MISALIGNED, 'A whole-day away must take each of its weekdays from midnight to midnight.');
            }
        }

        if (! $this->startsAt instanceof CarbonImmutable || ! $this->endsAt instanceof CarbonImmutable) {
            return;
        }

        $opens = SeriesClock::instantOn(SeriesClock::localDate($this->startsAt, $this->timezone), 0, $this->timezone);
        $closes = SeriesClock::instantOn(SeriesClock::localDate($this->endsAt, $this->timezone), 0, $this->timezone);

        if (! $opens->equalTo($this->startsAt) || ! $closes->equalTo($this->endsAt)) {
            throw InvalidUnavailability::because(InvalidUnavailability::ALL_DAY_MISALIGNED, 'A whole-day away must run from local midnight to local midnight on its own clock.');
        }
    }

    /**
     * @throws InvalidUnavailability
     */
    private function ensureWindowIsInsideItsDay(WindowSpec $window): void
    {
        if ($window->weekday < 0 || $window->weekday > 6) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_BOUNDS, 'A window must fall on a weekday from 0 (Sunday) to 6.');
        }

        if ($window->startsAtMinutes < 0 || $window->endsAtMinutes > self::MINUTES_IN_A_DAY) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_BOUNDS, 'A window must fall inside its own day.');
        }

        if ($window->endsAtMinutes <= $window->startsAtMinutes) {
            throw InvalidUnavailability::because(InvalidUnavailability::WINDOWS_BOUNDS, 'A window must end after it starts.');
        }
    }

    /**
     * A timezone the runtime actually knows — refused here, before anything is
     * written, rather than surfacing much later as Carbon's own exception from
     * inside a read (the same trap `SeriesSpec` closes).
     *
     * A one-off away is checked too: it is stored with a clock so that an edit
     * can turn it into a standing one without inventing a zone.
     *
     * @throws InvalidUnavailability
     */
    private function ensureTimezoneExists(): void
    {
        self::ensureTimezoneIsKnown($this->timezone);
    }

    /**
     * Asked before a static constructor reads a clock, too: `SeriesClock` would
     * let Carbon throw its own exception on an unknown zone first, and a
     * consumer keys on the reason, never on the class it came from.
     *
     * @throws InvalidUnavailability
     */
    private static function ensureTimezoneIsKnown(string $timezone): void
    {
        if (! in_array($timezone, timezone_identifiers_list(), true)) {
            throw InvalidUnavailability::because(InvalidUnavailability::TIMEZONE_INVALID, 'An away must be kept on a timezone the system knows.');
        }
    }
}

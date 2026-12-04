<?php

declare(strict_types=1);

namespace RobinsonRyan\Dibs\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use RobinsonRyan\Dibs\Models\Booking;
use RobinsonRyan\Dibs\Models\BookingHost;
use RobinsonRyan\Dibs\Models\Slot;

/**
 * Asks whether a host is already spoken for in a window. A query, never a
 * solver: the package does not compute joint availability (D8).
 *
 * Two things spoke for a host's time: a live booking, and — since 0.4.0 — an
 * away (D19). `isAway()` is the second half, and every reading of "free" in the
 * package puts both questions.
 */
final class OverlapCheck
{
    /**
     * The host's active bookings (any role) whose slot overlaps [$start, $end):
     * touching endpoints do not overlap. Public API whether or not a caller
     * opts into the booking-time guard (R19).
     *
     * @return Collection<int, Booking>
     */
    public static function for(Model $host, CarbonInterface $start, CarbonInterface $end): Collection
    {
        return self::query($host, $start, $end)->get();
    }

    /**
     * The same question asked of a slot about to be claimed, which is why the
     * slot's own bookings are not counted: one host seating two attendees in a
     * shared capacity-N slot is not double-booked with themselves (R19) —
     * unless hosts are exclusive (D18), when they are.
     *
     * @return Collection<int, Booking>
     */
    public static function forSlot(Model $host, Slot $slot): Collection
    {
        $booking = Dibs::make(Booking::class);

        $query = self::query($host, $slot->starts_at, $slot->ends_at);

        if (! self::hostsAreExclusive()) {
            $query->where($booking->qualifyColumn('slot_id'), '!=', (string) $slot->getKey());
        }

        return $query->get();
    }

    /**
     * Whether a live booking on the very slot being asked about makes its host
     * busy for that slot — `config('dibs.exclusive_hosts')`, and the one place
     * the package reads it (D18).
     *
     * Off by default, which is the R19 rule: one host may seat several
     * attendees in one capacity-N session. On when an appointment is
     * one-to-one, and then a host already claimed on the slot stops counting
     * towards its capacity, drops out of `freeHolders`, and is refused by the
     * `guardHostOverlap` assignment guard.
     */
    public static function hostsAreExclusive(): bool
    {
        return (bool) config('dibs.exclusive_hosts', false);
    }

    /**
     * The other half of "busy" (D19): an away covering any part of
     * `[$start, $end)` makes its scope busy for that time, with nothing booked
     * against them at all.
     *
     * Two scopes answer for one time. The host's own aways always count; the
     * `$context` the time belongs to counts when the caller knows it, because a
     * context-wide away — the ward hall is the youth conference tonight — makes
     * everybody on that calendar busy at once.
     *
     * It is a **report**, exactly as D15 says: `AssignBookingHost` still refuses
     * only a real double booking, so a leader may knowingly put an appointment
     * on somebody who is away. Nothing here cancels, moves or edits anything.
     */
    public static function isAway(Model $host, CarbonInterface $start, CarbonInterface $end, ?Model $context = null): bool
    {
        $scopes = $context instanceof Model ? [$host, $context] : [$host];

        return Unavailabilities::coveringAny($scopes, $start, $end)->isNotEmpty();
    }

    /**
     * The host's active bookings in any role, unfetched — the shared spine of
     * the booking-time guard and of `Support\\HostAvailability` (D15).
     *
     * @return Builder<Booking>
     */
    public static function query(Model $host, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $bookingHost = Dibs::make(BookingHost::class);

        return Dibs::query(Booking::class)
            ->active()
            ->whereHas('hosts', fn (Builder $hosts): Builder => $hosts
                ->where($bookingHost->qualifyColumn('host_type'), $host->getMorphClass())
                ->where($bookingHost->qualifyColumn('host_id'), (string) $host->getKey()))
            ->whereHas('slot', fn (Builder $slots): Builder => self::overlappingSlots($slots, $start, $end));
    }

    /**
     * The one definition of "overlaps" in this package: a slot overlaps
     * `[$start, $end)` when it starts before the end and ends after the start,
     * so a slot that ends exactly when the window opens does not conflict.
     * Every Eloquent caller reads it here. `Slot::bookable(requireFreeHost:)`
     * restates it as column-to-column SQL because it compares two slot rows
     * rather than a row against two bound instants (B37).
     *
     * @template TSlot of Model
     *
     * @param  Builder<TSlot>  $slots
     * @return Builder<TSlot>
     */
    public static function overlappingSlots(Builder $slots, CarbonInterface $start, CarbonInterface $end): Builder
    {
        $slot = Dibs::make(Slot::class);

        return $slots
            ->where($slot->qualifyColumn('starts_at'), '<', Slot::instant($end))
            ->where($slot->qualifyColumn('ends_at'), '>', Slot::instant($start));
    }
}

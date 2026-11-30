<?php

namespace App\Services\Booking;

use App\Models\Resource;
use Carbon\CarbonInterface;

/**
 * Prices a booking from the resource's rates.
 *
 * A resource may charge a different evening rate from EVENING_STARTS onwards. A
 * booking that straddles the cutoff is split, so 5pm–7pm is one hour at the day
 * rate and one at the evening rate. Without an evening rate the day rate
 * applies all day.
 *
 * A resource may also charge different rates on Saturday and Sunday. The day a
 * booking starts on decides which rates apply to the whole of it.
 */
class BookingPricer
{
    public const EVENING_STARTS = '18:00';

    public function price(Resource $resource, CarbonInterface $startsAt, CarbonInterface $endsAt): float
    {
        $weekend = $startsAt->isWeekend();
        $totalMinutes = max(0, $startsAt->diffInMinutes($endsAt));
        $eveningMinutes = $this->eveningMinutes($startsAt, $endsAt);
        $dayMinutes = $totalMinutes - $eveningMinutes;

        $amount = $resource->dayRate($weekend) * $dayMinutes / 60
            + $resource->eveningRate($weekend) * $eveningMinutes / 60;

        return round($amount, 2);
    }

    private function eveningMinutes(CarbonInterface $startsAt, CarbonInterface $endsAt): int
    {
        $eveningStarts = $startsAt->copy()->setTimeFromTimeString(self::EVENING_STARTS);
        $from = $startsAt->greaterThan($eveningStarts) ? $startsAt : $eveningStarts;

        return $endsAt->greaterThan($from) ? (int) $from->diffInMinutes($endsAt) : 0;
    }
}

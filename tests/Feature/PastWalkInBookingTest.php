<?php

use App\Enums\BookingStatus;
use App\Enums\ResourceStatus;
use App\Enums\Role;
use App\Models\DateOverride;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\User;

/**
 * Staff sometimes forget to record a walk-in until after the hour has
 * started or ended. The walk-in endpoint must accept an earlier slot of
 * today; self-service booking must still refuse past times.
 */
beforeEach(function () {
    $this->travelTo(now()->setTime(18, 0));

    DateOverride::query()->create([
        'date' => now()->toDateString(),
        'is_closed' => false,
        'open_time' => '06:00',
        'close_time' => '23:00',
    ]);

    $this->court = Resource::factory()->create(['status' => ResourceStatus::Available]);
});

function pastWalkInUser(Role $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role->value);

    return $user;
}

it('lets staff log a walk-in for an hour that already passed today', function () {
    $admin = pastWalkInUser(Role::ClubAdmin);

    $this->actingAs($admin)
        ->post(route('bookings.store-walk-in'), [
            'bookings' => [[
                'resource_id' => $this->court->id,
                'starts_at' => now()->setTime(16, 0)->toDateTimeString(),
                'ends_at' => now()->setTime(17, 0)->toDateTimeString(),
            ]],
            'customer' => ['mode' => 'new', 'name' => 'Forgotten Walk-in', 'phone' => '09170000000'],
            'mark_paid' => true,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $booking = ResourceBooking::query()->where('resource_id', $this->court->id)->sole();

    expect($booking->status)->toBe(BookingStatus::Approved)
        ->and($booking->starts_at->format('H:i'))->toBe('16:00');
});

it('still refuses a past slot through self-service booking', function () {
    $this->actingAs(pastWalkInUser(Role::Player))
        ->post(route('bookings.store-bulk'), [
            'bookings' => [[
                'resource_id' => $this->court->id,
                'starts_at' => now()->setTime(16, 0)->toDateTimeString(),
                'ends_at' => now()->setTime(17, 0)->toDateTimeString(),
            ]],
        ])
        ->assertSessionHasErrors('bookings.0.starts_at');

    expect(ResourceBooking::query()->count())->toBe(0);
});

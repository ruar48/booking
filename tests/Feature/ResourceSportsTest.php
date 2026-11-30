<?php

use App\Enums\Role;
use App\Enums\Sport;
use App\Models\Resource;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

function resourceSportsAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(Role::ClubAdmin->value);

    return $user;
}

it('counts resources per sport in enum order, including sports with none', function () {
    Resource::factory()->count(2)->create(['sport' => Sport::Pickleball]);
    Resource::factory()->create(['sport' => Sport::Billiards, 'resource_number' => '1']);
    Resource::factory()->create(['sport' => Sport::PickleRange, 'resource_number' => '1']);

    $this->actingAs(resourceSportsAdmin())
        ->get(route('resources.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('stats.total', 4)
            ->where('stats.by_sport', [
                'pickleball' => 2,
                'billiards' => 1,
                'table_tennis' => 0,
                'pickle_range' => 1,
            ]));
});

it('accepts the new sports when creating a resource', function (Sport $sport) {
    $this->actingAs(resourceSportsAdmin())
        ->post(route('resources.store'), [
            'sport' => $sport->value,
            'name' => $sport->label().' 1',
            'resource_number' => '1',
            'hourly_rate' => 15,
        ])
        ->assertSessionHasNoErrors();

    expect(Resource::query()->where('sport', $sport)->count())->toBe(1);
})->with([Sport::TableTennis, Sport::PickleRange]);

it('saves weekend rates, and needs the weekend day rate with the evening one', function () {
    $court = Resource::factory()->create(['sport' => Sport::Pickleball, 'surface_type' => 'acrylic', 'location_type' => 'indoor']);
    $payload = [
        ...$court->only(['name', 'resource_number', 'surface_type', 'location_type']),
        'sport' => Sport::Pickleball->value,
        'hourly_rate' => 100,
        'evening_rate' => 150,
        'weekend_hourly_rate' => 150,
        'weekend_evening_rate' => 200,
    ];

    $this->actingAs(resourceSportsAdmin())
        ->put(route('resources.update', $court), [...$payload, 'weekend_hourly_rate' => null])
        ->assertSessionHasErrors('weekend_hourly_rate');

    $this->put(route('resources.update', $court), $payload)->assertSessionHasNoErrors();

    expect($court->refresh())
        ->weekend_hourly_rate->toBe('150.00')
        ->weekend_evening_rate->toBe('200.00');

    $this->put(route('resources.update', $court), [...$payload, 'weekend_hourly_rate' => null, 'weekend_evening_rate' => null])
        ->assertSessionHasNoErrors();

    expect($court->refresh()->weekend_hourly_rate)->toBeNull();
});

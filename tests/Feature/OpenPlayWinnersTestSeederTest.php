<?php

use App\Enums\MatchStatus;
use App\Enums\OpenPlayStackStatus;
use App\Models\OpenPlaySession;
use App\Models\Resource;
use App\Support\OpenPlayMatchingSettings;
use Database\Seeders\OpenPlayWinnersTestSeeder;

it('seeds a live session played with winners playing winners, left for staff to call', function () {
    Resource::factory()->count(2)->sequence(['resource_number' => '1'], ['resource_number' => '2'])->create();

    $this->seed(OpenPlayWinnersTestSeeder::class);

    $session = OpenPlaySession::query()->where('title', 'Live Test Open Play (seeded)')->sole();
    $settings = OpenPlayMatchingSettings::current();

    expect($settings->mixAllLevels)->toBeTrue()
        ->and($settings->winnersPlayWinners)->toBeTrue()
        ->and($settings->autoAssign)->toBeFalse()
        ->and($settings->allowManualAssignment)->toBeTrue()
        // Both courts are in play, with people waiting and results to show.
        ->and($session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->distinct()->count('resource_id'))->toBe(2)
        ->and($session->stackEntries()->where('status', OpenPlayStackStatus::Waiting)->count())->toBeGreaterThan(4)
        ->and($session->stackGames()->where('status', MatchStatus::Completed)->count())->toBeGreaterThan(5)
        ->and($session->stackGames()->where('winners_match', true)->exists())->toBeTrue();
});

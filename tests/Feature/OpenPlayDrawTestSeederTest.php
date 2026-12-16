<?php

use App\Enums\MatchStatus;
use App\Enums\OpenPlayStackStatus;
use App\Models\OpenPlaySession;
use App\Models\Resource;
use App\Services\OpenPlayStackService;
use App\Support\OpenPlayMatchingSettings;
use Database\Seeders\OpenPlayDrawTestSeeder;

it('seeds a live session played with draws, left for staff to call', function () {
    Resource::factory()->count(2)->sequence(['resource_number' => '1'], ['resource_number' => '2'])->create();

    $this->seed(OpenPlayDrawTestSeeder::class);

    $session = OpenPlaySession::query()->where('title', 'Live Test Open Play (seeded)')->sole();
    $settings = OpenPlayMatchingSettings::current();

    expect($settings->mixUpPlayers)->toBeTrue()
        ->and($settings->mixAllLevels)->toBeTrue()
        ->and($settings->winnersPlayWinners)->toBeFalse()
        ->and($settings->autoAssign)->toBeFalse()
        ->and($session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->distinct()->count('resource_id'))->toBe(2)
        ->and($session->stackEntries()->where('status', OpenPlayStackStatus::Waiting)->count())->toBeGreaterThan(6)
        ->and($session->stackGames()->where('status', MatchStatus::Completed)->count())->toBeGreaterThan(5)
        ->and($session->stackGames()->where('winners_match', true)->exists())->toBeFalse();
});

it('leaves the two players the draw passes over to play next', function () {
    Resource::factory()->count(2)->sequence(['resource_number' => '1'], ['resource_number' => '2'])->create();
    $this->seed(OpenPlayDrawTestSeeder::class);

    $session = OpenPlaySession::query()->where('title', 'Live Test Open Play (seeded)')->sole();
    $court = $session->resources()->orderBy('resource_number')->first();
    $service = app(OpenPlayStackService::class);

    // Staff finish a game and call the next one, as they would on the night.
    $service->finishGame($session, $court, 11, 6);
    $service->callNext($session, $court);

    $missed = $session->stackEntries()->whereNotNull('missed_draw_game')->get();
    $board = $service->board($session, forStaff: true);

    expect($missed)->not->toBeEmpty()
        ->and($missed->every(fn ($entry): bool => $entry->status === OpenPlayStackStatus::Waiting))->toBeTrue()
        // They're promised the next game, and the board shows it.
        ->and(collect($board['nextUp'][0])->intersect($missed->pluck('id'))->count())->toBe($missed->count());
});

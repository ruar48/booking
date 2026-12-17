<?php

use App\Enums\MatchStatus;
use App\Enums\OpenPlayBoardStatus;
use App\Enums\OpenPlayStackStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\TeamSize;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayRegistration;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayStackEntry;
use App\Models\Player;
use App\Models\Resource;
use App\Models\User;
use App\Services\OpenPlay\OpenPlayLeaderboard;
use App\Services\OpenPlay\PaddleMatchmaker;
use App\Services\OpenPlayStackService;
use App\Support\OpenPlayMatchingSettings;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Who paddle stacking puts on court together, what it records, and the public
 * display built from it.
 */

// These tests watch what the automatic caller picks; it is off by default.
beforeEach(fn () => OpenPlayMatchingSettings::save(['auto_assign' => true]));

function skillStaff(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole(RoleEnum::ClubAdmin->value);

    return $user;
}

function skillSession(int $courts = 1, array $attributes = []): OpenPlaySession
{
    $session = OpenPlaySession::factory()->paddleStacking()->create([
        'team_size' => TeamSize::Doubles,
        'price_per_player' => 0,
        'starts_at' => now()->subMinutes(10),
        'ends_at' => now()->addHours(2),
        ...$attributes,
    ]);

    for ($number = 1; $number <= $courts; $number++) {
        $session->resources()->attach(
            Resource::factory()->create(['name' => "Court {$number}", 'resource_number' => (string) $number])->id,
        );
    }

    return $session;
}

/**
 * Registers players and stacks them in order, one letter each: B, I, A or P
 * (professional).
 *
 * @return array<int, int> Player ids, in order.
 */
function skillStack(OpenPlaySession $session, string $levels): array
{
    $names = ['B' => 'beginner', 'I' => 'intermediate', 'A' => 'advanced', 'P' => 'professional'];

    return collect(str_split($levels))->map(function (string $letter) use ($session, $names): int {
        $player = Player::factory()->create(['experience_level' => $names[$letter], 'skill_rating' => 1200]);

        OpenPlayRegistration::query()->create([
            'open_play_session_id' => $session->id,
            'player_id' => $player->id,
            'payment_status' => PaymentStatus::Paid,
            'amount' => 0,
        ]);

        app(OpenPlayStackService::class)->stack($session, $player);

        return $player->id;
    })->all();
}

/** The levels on a court, e.g. "AAII". */
function skillOnCourt(OpenPlaySession $session, string $court = 'Court 1'): string
{
    return $session->stackEntries()
        ->with('player')
        ->where('status', OpenPlayStackStatus::Playing)
        ->where('resource_id', $session->resources()->where('name', $court)->sole()->id)
        ->get()
        ->map(fn (OpenPlayStackEntry $entry): string => strtoupper($entry->player->experience_level[0]))
        ->sort()
        ->implode('');
}

/** Everyone stacked so far has had their first game: from here on, games are drawn. */
function skillAllPlayed(OpenPlaySession $session): void
{
    $session->stackEntries()->update(['games_played' => 1]);
}

function skillWaiting(OpenPlaySession $session): array
{
    return $session->stackEntries()
        ->where('status', OpenPlayStackStatus::Waiting)
        ->orderBy('position')
        ->pluck('player_id')
        ->all();
}

it('waits for four of the same level instead of taking the first four in line', function () {
    $session = skillSession();
    [$a, $b1, $b2, $b3, $b4] = skillStack($session, 'ABBBB');

    expect(skillOnCourt($session))->toBe('BBBB')
        ->and(skillWaiting($session))->toBe([$a]);
});

it('never puts an advanced player in a game with beginners', function () {
    OpenPlayMatchingSettings::save(['mix_advanced_intermediate' => true, 'mix_intermediate_beginner' => true]);

    foreach (['ABBB', 'AABB', 'AAAB', 'PBBB', 'AIBB'] as $line) {
        $session = skillSession();
        skillStack($session, $line);

        expect(skillOnCourt($session))->toBe('');
    }
});

it('lets advanced players join intermediates, but not the other way around', function (string $line, string $onCourt) {
    $session = skillSession();
    skillStack($session, $line);

    expect(skillOnCourt($session))->toBe($onCourt);
})->with([
    'two and two' => ['AAII', 'AAII'],
    'one and three' => ['AIII', 'AIII'],
    'three advanced would move an intermediate up' => ['AAAI', ''],
    'professionals play with advanced' => ['PAAA', 'AAAP'],
]);

it('mixes intermediates into beginner games only when that is enabled', function () {
    $off = skillSession();
    skillStack($off, 'IIBB');
    expect(skillOnCourt($off))->toBe('');

    OpenPlayMatchingSettings::save(['mix_intermediate_beginner' => true]);

    $on = skillSession();
    skillStack($on, 'IIBB');
    expect(skillOnCourt($on))->toBe('BBII');

    // Three intermediates and a beginner would move the beginner up.
    $up = skillSession();
    skillStack($up, 'IIIB');
    expect(skillOnCourt($up))->toBe('');
});

it('refuses uneven teams when only even ones are allowed', function () {
    OpenPlayMatchingSettings::save(['max_team_gap' => 0]);

    $uneven = skillSession();
    skillStack($uneven, 'AIII');
    expect(skillOnCourt($uneven))->toBe('');

    $even = skillSession();
    skillStack($even, 'AAII');
    expect(skillOnCourt($even))->toBe('AAII');
});

it('splits a mixed group so each team has one of each', function () {
    $session = skillSession();
    skillStack($session, 'AAII');

    $teams = $session->stackGames()->sole()->players
        ->groupBy('team')
        ->map(fn ($players) => $players->map(fn ($player) => $player->skill_level->value)->sort()->values()->all());

    expect($teams[1])->toBe(['advanced', 'intermediate'])
        ->and($teams[2])->toBe(['advanced', 'intermediate']);
});

it('builds the game around whoever is first in line, even if another level could fill the court', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'AIIIII');

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    expect(skillOnCourt($session))->toBe('AIII');
});

it('calls the player first in line with the next three rather than a player who just finished', function () {
    $session = skillSession();
    skillStack($session, 'IIII');
    [$marco] = skillStack($session, 'AIII');

    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), 11, 9);

    expect(skillOnCourt($session))->toBe('AIII')
        ->and(skillWaiting($session))->toHaveCount(4)->not->toContain($marco);
});

it('takes the next players in line who may play together', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'AIBAIBBAIIA');

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    // 1, 2, 4 and 5: the Beginner in between can't join them.
    $onCourt = $session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->orderBy('position')->pluck('player_id')->all();
    expect($onCourt)->toBe([$players[0], $players[1], $players[3], $players[4]]);
});

it('keeps the first in line with their own level when same level comes first', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'prioritize_same_level' => true]);
    $session = skillSession();
    skillStack($session, 'AIIIAAA');

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    expect(skillOnCourt($session))->toBe('AAAA');
});

it('moves on to the next in line when no fair game includes the first', function () {
    $session = skillSession();
    [$advanced] = skillStack($session, 'ABBBB');

    expect(skillOnCourt($session))->toBe('BBBB')
        ->and(skillWaiting($session))->toBe([$advanced]);
});

it('puts a player skipped too often ahead of the line', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIIII');
    $last = $session->stackEntries()->where('player_id', $players[4])->sole();
    $last->update(['times_skipped' => PaddleMatchmaker::MAX_SKIPS]);
    Player::query()->findOrFail($players[4])->update(['experience_level' => 'advanced']);

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    expect(skillOnCourt($session))->toBe('AIII')
        ->and($last->fresh()->times_skipped)->toBe(0);
});

it('serves the level whose front player has waited longest', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'mix_advanced_intermediate' => false]);
    $session = skillSession();
    skillStack($session, 'BIIIIBBB');

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    expect(skillOnCourt($session))->toBe('BBBB');
});

it('never shares a player between two courts', function () {
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBIIIIB');

    expect(skillOnCourt($session, 'Court 1'))->toBe('BBBB')
        ->and(skillOnCourt($session, 'Court 2'))->toBe('IIII')
        ->and(skillWaiting($session))->toHaveCount(1);
});

it('does not call a player who is on court in another running session', function () {
    $first = skillSession();
    $players = skillStack($first, 'BBBB');

    $second = skillSession();
    skillStack($second, 'BBB');
    OpenPlayRegistration::query()->create([
        'open_play_session_id' => $second->id,
        'player_id' => $players[0],
        'payment_status' => PaymentStatus::Paid,
        'amount' => 0,
    ]);
    app(OpenPlayStackService::class)->stack($second, Player::query()->findOrFail($players[0]));

    expect(skillOnCourt($second))->toBe('');
});

it('never changes a registered level', function () {
    $session = skillSession();
    [$a] = skillStack($session, 'AIII');
    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), 11, 5);

    expect(Player::query()->find($a)->experience_level)->toBe('advanced');
});

it('records the result, returns the players to the line and ranks every level together', function () {
    $session = skillSession();
    skillStack($session, 'AAII');
    $court = $session->resources()->sole();

    $this->actingAs(skillStaff())
        ->post(route('open-play.courts.finish', [$session, $court]), ['team1_score' => 11, 'team2_score' => 8])
        ->assertRedirect();

    $game = $session->stackGames()->where('status', MatchStatus::Completed)->sole();

    expect($game->winningTeam())->toBe(1)
        ->and($game->completed_at)->not->toBeNull()
        // Nobody else is here, and the same four don't go straight back on.
        ->and($session->stackGames()->where('status', MatchStatus::InProgress)->count())->toBe(0);

    $standings = app(OpenPlayLeaderboard::class)->standings($session);

    expect($standings)->toHaveCount(4)
        ->and(array_column($standings, 'rank'))->toBe([1, 2, 3, 4])
        ->and($standings[0])->toMatchArray(['wins' => 1, 'losses' => 0, 'games' => 1, 'winRate' => 100])
        ->and($standings[1])->toMatchArray(['wins' => 1, 'losses' => 0])
        ->and($standings[3])->toMatchArray(['wins' => 0, 'losses' => 1, 'games' => 1, 'winRate' => 0])
        ->and($standings[0])->not->toHaveKey('points');
});

it('still finishes a game without a score, which counts for nobody', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');

    $this->actingAs(skillStaff())
        ->post(route('open-play.courts.finish', [$session, $session->resources()->sole()]))
        ->assertSessionHasNoErrors();

    expect($session->stackGames()->where('status', MatchStatus::Completed)->sole()->winningTeam())->toBeNull()
        ->and(app(OpenPlayLeaderboard::class)->standings($session))->toBe([]);
});

it('rejects a tied or half-entered final score', function (array $score) {
    $session = skillSession();
    skillStack($session, 'BBBB');

    $this->actingAs(skillStaff())
        ->post(route('open-play.courts.finish', [$session, $session->resources()->sole()]), $score)
        ->assertSessionHasErrors();

    expect($session->stackGames()->sole()->status)->toBe(MatchStatus::InProgress);
})->with([
    'tied' => [['team1_score' => 9, 'team2_score' => 9]],
    'half' => [['team1_score' => 11]],
]);

it('follows a corrected result without counting it twice', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), 11, 5);
    $game = $session->stackGames()->where('status', MatchStatus::Completed)->sole();

    $this->actingAs(skillStaff())
        ->patch(route('open-play.stack-games.result', [$session, $game]), ['team1_score' => 5, 'team2_score' => 11])
        ->assertRedirect();

    $rows = collect(app(OpenPlayLeaderboard::class)->standings());

    expect($game->fresh()->winningTeam())->toBe(2)
        ->and($rows->sum('wins'))->toBe(2)
        ->and($rows->sum('games'))->toBe(4);
});

it('does not let another session\'s game be corrected through this one', function () {
    $session = skillSession();
    $other = skillSession();
    skillStack($other, 'BBBB');

    $this->actingAs(skillStaff())
        ->patch(route('open-play.stack-games.result', [$session, $other->stackGames()->sole()]), ['team1_score' => 11, 'team2_score' => 1])
        ->assertNotFound();
});

it('lets staff pick a group, within the rules unless they override them', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'IIIBA');
    $court = $session->resources()->sole();
    $ids = $session->stackEntries()->orderBy('position')->pluck('id')->all();
    $assign = fn (array $entries, bool $override) => $this->actingAs(skillStaff())
        ->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $entries, 'override' => $override]);

    $assign([$ids[0], $ids[1], $ids[2], $ids[3]], false);
    expect(skillOnCourt($session))->toBe('');

    // Not even an override puts Advanced with Beginner.
    $assign([$ids[0], $ids[1], $ids[3], $ids[4]], true);
    expect(skillOnCourt($session))->toBe('');

    $assign([$ids[0], $ids[1], $ids[2], $ids[3]], true);
    expect(skillOnCourt($session))->toBe('BIII');
});

it('swaps a called player and gives the one swapped out their place back', function () {
    $session = skillSession();
    [$p1, $p2, $p3, $p4, $p5, $p6] = skillStack($session, 'BBBBBB');
    $court = $session->resources()->sole();
    $entry = fn (int $player): int => $session->stackEntries()->where('player_id', $player)->value('id');

    $this->actingAs(skillStaff())->post(route('open-play.courts.assign', [$session, $court]), [
        'entry_ids' => [$entry($p1), $entry($p2), $entry($p3), $entry($p6)],
        'override' => true,
    ]);

    expect(skillWaiting($session))->toBe([$p4, $p5])
        ->and($session->stackGames()->where('status', MatchStatus::Cancelled)->count())->toBe(1)
        ->and($session->stackGames()->where('status', MatchStatus::InProgress)->count())->toBe(1);
});

it('keeps the teams staff choose, and balances only the players left over', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIBB');
    $court = $session->resources()->sole();
    $entryIds = $session->stackEntries()->pluck('id', 'player_id');
    [$i1, $i2, $b1, $b2] = array_map(fn (int $player): int => $entryIds[$player], $players);
    $assign = fn (array $teams) => $this->actingAs(skillStaff())->post(route('open-play.courts.assign', [$session, $court]), [
        'entry_ids' => [$i1, $i2, $b1, $b2],
        'override' => true,
        'teams' => $teams,
    ]);
    $team = fn (int $number): array => $session->stackGames()->where('status', MatchStatus::InProgress)->sole()
        ->players()->where('team', $number)->orderBy('player_id')->pluck('player_id')->all();

    // Balancing would never pair the two Intermediates.
    $assign([$i1 => 2, $i2 => 2]);
    expect($team(1))->toBe([$players[2], $players[3]])
        ->and($team(2))->toBe([$players[0], $players[1]]);

    // Changing partners on a court already in play.
    $assign([$i1 => 1, $b2 => 1, $i2 => 2, $b1 => 2]);
    expect($team(1))->toBe([$players[0], $players[3]])
        ->and($team(2))->toBe([$players[1], $players[2]]);

    // Three on one team is refused, and the game goes on.
    $assign([$i1 => 1, $i2 => 1, $b1 => 1]);
    expect($team(1))->toBe([$players[0], $players[3]]);

    $assign([$i1 => 3])->assertSessionHasErrors('teams.'.$i1);
});

it('holds chosen teams to the team gap unless overridden', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'mix_intermediate_beginner' => true, 'max_team_gap' => 0]);
    $session = skillSession();
    skillStack($session, 'IIBB');
    $court = $session->resources()->sole();
    $ids = $session->stackEntries()->orderBy('position')->pluck('id')->all();
    $assign = fn (bool $override) => $this->actingAs(skillStaff())->post(route('open-play.courts.assign', [$session, $court]), [
        'entry_ids' => $ids,
        'override' => $override,
        'teams' => [$ids[0] => 1, $ids[1] => 1],
    ]);

    $assign(false);
    expect(skillOnCourt($session))->toBe('');

    $assign(true);
    expect(skillOnCourt($session))->toBe('BBII');
});

/** Locks two players in as partners. */
function skillLock(OpenPlaySession $session, int $one, int $two): void
{
    $entry = fn (int $player) => $session->stackEntries()->where('player_id', $player)->sole();

    app(OpenPlayStackService::class)->lockPartners($session, $entry($one), $entry($two)->id);
}

/** The player ids on each team of the game being played. */
function skillTeams(OpenPlaySession $session): array
{
    $game = $session->stackGames()->where('status', MatchStatus::InProgress)->sole();

    return array_map(
        fn (int $team): array => $game->players()->where('team', $team)->orderBy('player_id')->pluck('player_id')->all(),
        [1, 2],
    );
}

it('calls locked-in partners together, on the same team, game after game', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'BBBB');
    $court = $session->resources()->sole();
    $service = app(OpenPlayStackService::class);
    skillLock($session, $players[0], $players[3]);

    for ($game = 0; $game < 3; $game++) {
        $service->callNext($session, $court);
        expect(skillTeams($session))->toContain([$players[0], $players[3]]);

        $service->finishGame($session, $court);
        OpenPlayStackEntry::query()->update(['rests_through_game' => null]);
    }
});

it('puts locked-in partners at the later of their two places', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'BBBBBB');
    $service = app(OpenPlayStackService::class);
    skillLock($session, $players[0], $players[4]);

    $waiting = collect($service->board($session)['waiting'])->pluck('playerId')->all();
    expect($waiting)->toBe([$players[1], $players[2], $players[3], $players[0], $players[4], $players[5]]);

    // The three ahead of the pair keep their place, so the last one joins them.
    $court = $session->resources()->sole();
    $called = fn (): array => collect(skillTeams($session))->flatten()->sort()->values()->all();
    $service->callNext($session, $court);
    expect($called())->toBe([$players[1], $players[2], $players[3], $players[5]]);

    $service->finishGame($session, $court);
    OpenPlayStackEntry::query()->update(['rests_through_game' => null]);
    $service->callNext($session, $court);
    expect($called())->toContain($players[0], $players[4]);
});

it('never calls one locked-in partner without the other', function () {
    $session = skillSession();
    $players = skillStack($session, 'BBB');
    skillLock($session, $players[0], $players[1]);
    $session->stackEntries()->where('player_id', $players[1])->update(['rests_through_game' => 99]);
    skillStack($session, 'BB');

    expect(skillOnCourt($session))->toBe('');

    $resting = collect(app(OpenPlayStackService::class)->board($session)['waiting'])->where('resting', true)->pluck('playerId');
    expect($resting->sort()->values()->all())->toBe([$players[0], $players[1]]);
});

it('puts two locked-in pairs against each other, and mixes levels within the rules', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'mix_intermediate_beginner' => true]);
    $session = skillSession();
    $players = skillStack($session, 'IBIB');
    skillLock($session, $players[0], $players[2]);
    $service = app(OpenPlayStackService::class);

    // Two Intermediates on one team against two Beginners is too uneven.
    expect($service->board($session)['nextUp'])->toBe([]);

    $service->unlockPartners($session, $session->stackEntries()->where('player_id', $players[0])->sole());
    skillLock($session, $players[0], $players[1]);
    skillLock($session, $players[2], $players[3]);
    $service->callNext($session, $session->resources()->sole());

    expect(skillTeams($session))->toContain([$players[0], $players[1]])
        ->toContain([$players[2], $players[3]]);
});

it('unlocks partners when one sits out or the session ends', function () {
    $session = skillSession();
    $players = skillStack($session, 'BBI');
    $service = app(OpenPlayStackService::class);

    skillLock($session, $players[0], $players[1]);
    $service->sitOut($session, $session->stackEntries()->where('player_id', $players[0])->sole());
    expect($session->stackEntries()->whereNotNull('partner_entry_id')->count())->toBe(0);

    skillLock($session, $players[1], $players[2]);
    $session->update(['board_status' => OpenPlayBoardStatus::Live]);
    $service->endBoard($session, callOff: true);
    expect($session->stackEntries()->whereNotNull('partner_entry_id')->count())->toBe(0);
});

it('refuses partners who can never play together, are taken, or are not waiting', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'ABII');
    [$a, $b, $i1, $i2] = $session->stackEntries()->orderBy('position')->get()->all();
    $lock = fn (OpenPlayStackEntry $one, int $two) => $this->actingAs(skillStaff())
        ->put(route('open-play.stack.partner.lock', [$session, $one]), ['partner_entry_id' => $two]);
    $locked = fn (): int => $session->stackEntries()->whereNotNull('partner_entry_id')->count();

    $lock($a, $b->id);
    $lock($a, $a->id);
    expect($locked())->toBe(0);

    $lock($a, $i1->id);
    $lock($i2, $i1->id);
    expect($locked())->toBe(2);

    $other = skillSession();
    skillStack($other, 'B');
    $lock($b, $other->stackEntries()->sole()->id)->assertSessionHasErrors('partner_entry_id');

    $this->delete(route('open-play.stack.partner.unlock', [$session, $i1]));
    expect($locked())->toBe(0);

    $i2->update(['status' => OpenPlayStackStatus::SittingOut]);
    $lock($i1, $i2->id);
    expect($locked())->toBe(0);
});

it('keeps locked-in partners together when staff pick the players', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'BBBBB');
    $court = $session->resources()->sole();
    $ids = $session->stackEntries()->orderBy('position')->pluck('id')->all();
    skillLock($session, $players[0], $players[1]);
    $assign = fn (array $entries, array $teams = []) => $this->actingAs(skillStaff())
        ->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $entries, 'override' => true, 'teams' => $teams]);

    $assign([$ids[0], $ids[2], $ids[3], $ids[4]]);
    $assign([$ids[0], $ids[1], $ids[2], $ids[3]], [$ids[0] => 1, $ids[1] => 2]);
    expect(skillOnCourt($session))->toBe('');

    $assign([$ids[0], $ids[1], $ids[2], $ids[3]], [$ids[0] => 2]);
    expect(skillTeams($session))->toBe([[$players[2], $players[3]], [$players[0], $players[1]]]);
});

it('only lets staff lock partners in, and only for doubles', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'BB');
    [$one, $two] = $session->stackEntries()->get()->all();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $member->assignRole(RoleEnum::Player->value);

    $this->actingAs($member)->put(route('open-play.stack.partner.lock', [$session, $one]), ['partner_entry_id' => $two->id]);
    expect($one->refresh()->partner_entry_id)->toBeNull();

    skillLock($session, $one->player_id, $two->player_id);
    $this->actingAs($member)->delete(route('open-play.stack.partner.unlock', [$session, $one]));
    expect($one->refresh()->partner_entry_id)->toBe($two->id);

    $singles = skillSession(attributes: ['team_size' => TeamSize::Singles]);
    skillStack($singles, 'BB');
    [$one, $two] = $singles->stackEntries()->get()->all();
    $this->actingAs(skillStaff())->put(route('open-play.stack.partner.lock', [$singles, $one]), ['partner_entry_id' => $two->id]);
    expect($one->refresh()->partner_entry_id)->toBeNull();
});

it('honours the switches for manual assignment and overrides', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'allow_override' => false]);
    $session = skillSession();
    skillStack($session, 'IIIB');
    $court = $session->resources()->sole();
    $ids = $session->stackEntries()->pluck('id')->all();
    $this->actingAs(skillStaff());

    $this->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $ids, 'override' => true]);
    expect(skillOnCourt($session))->toBe('');

    OpenPlayMatchingSettings::save(['allow_override' => true, 'allow_manual_assignment' => false]);
    $this->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $ids, 'override' => true]);
    expect(skillOnCourt($session))->toBe('');
});

it('keeps matching rules and results to staff', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    $member = User::factory()->create(['email_verified_at' => now()]);
    $member->assignRole(RoleEnum::Player->value);
    $court = $session->resources()->sole();

    $this->actingAs($member)->put(route('open-play.matching.update', $session), ['mix_intermediate_beginner' => true]);
    $this->actingAs($member)->post(route('open-play.courts.finish', [$session, $court]), ['team1_score' => 11, 'team2_score' => 0]);
    $this->actingAs($member)->patch(route('open-play.courts.score', [$session, $court]), ['team1_score' => 5, 'team2_score' => 0]);

    expect(OpenPlayMatchingSettings::current()->mixIntermediateBeginner)->toBeFalse()
        ->and($session->stackGames()->sole())
        ->status->toBe(MatchStatus::InProgress)
        ->entry1_score->toBeNull();
});

it('saves the matching rules and calls whoever they now allow', function () {
    $session = skillSession();
    skillStack($session, 'IIBB');

    $this->actingAs(skillStaff())->put(route('open-play.matching.update', $session), [
        ...(new OpenPlayMatchingSettings)->toArray(),
        'auto_assign' => true,
        'mix_intermediate_beginner' => true,
    ])->assertSessionHasNoErrors();

    expect(skillOnCourt($session))->toBe('BBII');
});

it('keeps paddle games out of the bracket', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');

    expect($session->matches()->count())->toBe(0)
        ->and(OpenPlayMatch::query()->count())->toBe(1);
});

it('shows the live display to anyone, by first name and initial only', function () {
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBB');
    $user = $session->stackEntries()->orderBy('position')->first()->player->user;
    $user->update(['name' => 'Sarah Jane Mendoza', 'email' => 'sarah.private@example.com']);
    $user->players()->first()->update(['phone' => '09170000000', 'address' => '12 Secret St']);

    $response = $this->get(route('open-play.display'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('open-play/display')
            ->where('level', null)
            ->where('display.session.status', 'live')
            ->has('display.courts', 2)
            ->where('display.courts.0.status', 'in_progress')
            ->has('display.courts.0.players', 4)
            ->where('display.courts.0.players.0.name', 'Sarah M.')
            ->missing('display.courts.0.players.0.playerId')
            ->missing('display.courts.0.players.0.gender')
            ->where('display.courts.1.status', 'available')
            ->has('display.queue', 1)
            ->where('display.queue.0.level', 'beginner'));

    expect($response->getContent())
        ->not->toContain('Mendoza')
        ->not->toContain('sarah.private@example.com')
        ->not->toContain('09170000000')
        ->not->toContain('Secret St');
});

it('shows the display with no session at all, and ignores a nonsense level', function () {
    $this->get(route('open-play.display', ['level' => 'advanced']))
        ->assertInertia(fn (Assert $page) => $page->where('level', 'advanced')->where('display.session', null));

    $this->get('/open-play/display?level[]=x')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('level', null));
});

it('refreshes the display as soon as something changes', function () {
    $session = skillSession();
    $this->get(route('open-play.display'))
        ->assertInertia(fn (Assert $page) => $page->has('display.queue', 0));

    skillStack($session, 'B');

    $this->get(route('open-play.display'))
        ->assertInertia(fn (Assert $page) => $page->has('display.queue', 1));
});

it('lists past matches on the display, by level', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), 11, 7);

    $this->get(route('open-play.display'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('open-play/display')
            ->has('history.data', 1)
            ->where('history.data.0.score', [11, 7])
            ->where('history.data.0.winner', 1));

    $this->get(route('open-play.display', ['level' => 'advanced']))
        ->assertInertia(fn (Assert $page) => $page->has('history.data', 0));

    $this->get('/open-play/display/history')->assertRedirect('/open-play/display');
});

it('does not rate limit a venue full of phones on the display', function () {
    for ($i = 0; $i < 150; $i++) {
        $status = $this->get(route('open-play.display'))->getStatusCode();
    }

    expect($status)->toBe(200);
});

it('clears courts left playing long after a session is over', function () {
    $session = skillSession();
    skillStack($session, 'BBBBB');
    $session->update(['ends_at' => now()->subHours(4), 'starts_at' => now()->subHours(6)]);

    $this->artisan('open-play:sync-stacks')->assertSuccessful();

    expect($session->stackEntries()->where('status', OpenPlayStackStatus::SittingOut)->count())->toBe(5)
        ->and($session->stackGames()->sole()->status)->toBe(MatchStatus::Cancelled);
});

it('picks up a level edited between taps', function () {
    $session = skillSession();
    [$a] = skillStack($session, 'ABBB');
    expect(skillOnCourt($session))->toBe('');

    // Staff fix the level on the player's profile.
    Player::query()->findOrFail($a)->update(['experience_level' => 'beginner']);
    $this->artisan('open-play:sync-stacks')->assertSuccessful();

    expect(skillOnCourt($session))->toBe('BBBB');
});

it('keeps finished players off the court until another game is called', function () {
    $session = skillSession();
    $players = skillStack($session, 'BBBBBBB');
    $court = $session->resources()->sole();
    $service = app(OpenPlayStackService::class);

    // Three left in line: not enough without the four who just played.
    $service->finishGame($session, $court, 11, 5);
    expect(skillOnCourt($session))->toBe('');

    // The eighth player completes a fresh group.
    [$eighth] = skillStack($session, 'B');

    $onCourt = $session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->pluck('player_id')->all();
    expect($onCourt)->toEqualCanonicalizing([...array_slice($players, 4), $eighth]);

    // Now a game has gone ahead of the first four, and they play next.
    $service->finishGame($session, $court, 11, 5);
    $onCourt = $session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->pluck('player_id')->all();
    expect($onCourt)->toEqualCanonicalizing(array_slice($players, 0, 4));
});

it('does not bring finished players back on another court in the same call', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession(courts: 2);
    $court = $session->resources()->where('name', 'Court 1')->sole();
    $service = app(OpenPlayStackService::class);

    skillStack($session, 'BBBB');
    $service->callNext($session, $court);
    skillStack($session, 'IIII');
    OpenPlayMatchingSettings::save(['auto_assign' => true]);

    // Both courts are free once this game ends, but only one group is rested.
    $service->finishGame($session, $court, 11, 5);

    expect(skillOnCourt($session, 'Court 1'))->toBe('IIII')
        ->and(skillOnCourt($session, 'Court 2'))->toBe('');
});

it('does not let sitting out and stacking again skip the rest', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    $service = app(OpenPlayStackService::class);
    $service->finishGame($session, $session->resources()->sole());

    $session->stackEntries()->get()->each(function (OpenPlayStackEntry $entry) use ($service, $session): void {
        $service->sitOut($session, $entry);
        $service->stack($session, $entry->player);
    });

    expect(skillOnCourt($session))->toBe('');
});

it('refuses a resting player picked by staff unless they override', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    $court = $session->resources()->sole();
    app(OpenPlayStackService::class)->finishGame($session, $court);
    $ids = $session->stackEntries()->pluck('id')->all();
    $this->actingAs(skillStaff());

    $this->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $ids, 'override' => false]);
    expect(skillOnCourt($session))->toBe('');

    $this->post(route('open-play.courts.assign', [$session, $court]), ['entry_ids' => $ids, 'override' => true]);
    expect(skillOnCourt($session))->toBe('BBBB');
});

it('calls whoever has played least before whoever has waited longest', function () {
    OpenPlayMatchingSettings::save(['mix_up_players' => false, 'auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIIII');

    // Everyone's place in line is the order above; the first has played most.
    foreach ([3, 1, 2, 2, 1] as $index => $games) {
        $session->stackEntries()->where('player_id', $players[$index])->update(['games_played' => $games]);
    }

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());
    expect(skillWaiting($session))->toBe([$players[0]]);
});

it('goes by arrival alone when fewest games first is off', function () {
    OpenPlayMatchingSettings::save(['mix_up_players' => false, 'auto_assign' => false, 'fewest_games_first' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIIII');
    $session->stackEntries()->where('player_id', $players[0])->update(['games_played' => 3]);

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());
    expect(skillWaiting($session))->toBe([$players[4]]);
});

it('starts a latecomer at the average of their level', function (array $played, int $expected) {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, str_repeat('I', count($played)).'B');

    foreach ($played as $index => $games) {
        $session->stackEntries()->where('player_id', $players[$index])->update(['games_played' => $games]);
    }

    [$latecomer] = skillStack($session, 'I');
    $entry = $session->stackEntries()->where('player_id', $latecomer)->sole();

    expect($entry->queueCount())->toBe($expected)
        // Only the order is affected: they have played nothing.
        ->and($entry->games_played)->toBe(0);
})->with([
    'session just started' => [[0, 0, 0], 0],
    'even average' => [[1, 2, 2, 3], 2],
    'rounded' => [[2, 3, 3], 3],
    'half rounds up' => [[2, 3], 3],
]);

it('gives no make-up games after a break, and never lowers a count', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIII');
    $service = app(OpenPlayStackService::class);
    $set = fn (int $player, int $games) => $session->stackEntries()->where('player_id', $player)->update(['games_played' => $games]);

    foreach ([1, 4, 3, 3] as $index => $games) {
        $set($players[$index], $games);
    }

    $back = function (int $player) use ($service, $session): int {
        $service->sitOut($session, $session->stackEntries()->where('player_id', $player)->sole());
        $service->stack($session, Player::query()->findOrFail($player));

        return $session->stackEntries()->where('player_id', $player)->sole()->queueCount();
    };

    // The others average 3.33.
    expect($back($players[0]))->toBe(3)
        ->and($back($players[1]))->toBe(4);
});

it('puts a latecomer with no games ahead of everyone who has played, unless latecomers start at the average', function (bool $average, bool $latecomerFirst) {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'average_latecomers' => $average]);
    $session = skillSession();
    $players = skillStack($session, 'III');
    $session->stackEntries()->update(['games_played' => 1]);
    [$latecomer] = skillStack($session, 'I');

    $waiting = app(OpenPlayStackService::class)->board($session)['waiting'];

    expect(array_column($waiting, 'playerId'))
        ->toBe($latecomerFirst ? [$latecomer, ...$players] : [...$players, $latecomer]);
})->with([
    'real games' => [false, true],
    'average' => [true, false],
]);

it('speaks on every display until staff turn announcements off', function () {
    $session = skillSession();
    $announcing = fn (bool $on) => $this->get(route('open-play.display'))
        ->assertInertia(fn (Assert $page) => $page->where('display.announcements.enabled', $on));

    $announcing(true);

    $member = User::factory()->create(['email_verified_at' => now()]);
    $member->assignRole(RoleEnum::Player->value);
    $this->actingAs($member)->put(route('open-play.announcements.update', $session), ['enabled' => false]);
    $announcing(true);

    $this->actingAs(skillStaff())
        ->put(route('open-play.announcements.update', $session), ['enabled' => false])
        ->assertSessionHasNoErrors();
    $announcing(false);

    $this->put(route('open-play.announcements.update', $session), ['enabled' => true]);
    $announcing(true);
});

it('saves the voice settings for every display, changing only what is sent', function () {
    $session = skillSession();
    $this->actingAs(skillStaff());

    $this->put(route('open-play.announcements.update', $session), ['delay' => 5, 'volume' => 60, 'repeat' => 2, 'say_next' => false])
        ->assertSessionHasNoErrors();
    $this->put(route('open-play.announcements.update', $session), ['enabled' => false]);

    $this->get(route('open-play.display'))->assertInertia(fn (Assert $page) => $page
        ->where('display.announcements.enabled', false)
        ->where('display.announcements.delay', 5)
        ->where('display.announcements.volume', 60)
        ->where('display.announcements.repeat', 2)
        ->where('display.announcements.say_next', false)
        ->where('display.announcements.say_court_call', true)
        ->where('display.announcements.say_result', true)
        // Scores are never spoken.
        ->missing('display.announcements.say_score'));

    $this->put(route('open-play.announcements.update', $session), ['delay' => 31, 'rate' => 9, 'repeat' => 0])
        ->assertSessionHasErrors(['delay', 'rate', 'repeat']);
});

it('keeps the board private and calls nobody until staff start the session', function () {
    $session = skillSession(attributes: ['board_status' => OpenPlayBoardStatus::NotStarted, 'board_started_at' => null]);
    skillStack($session, 'BBBBB');
    $court = $session->resources()->sole();
    $this->actingAs(skillStaff());

    $this->post(route('open-play.courts.call', [$session, $court]));
    expect(skillOnCourt($session))->toBe('');

    $this->get(route('open-play.display'))->assertInertia(fn (Assert $page) => $page
        ->where('display.session.status', 'not_started')
        ->has('display.courts', 0)
        ->has('display.queue', 0));

    $this->post(route('open-play.board.start', $session))->assertRedirect();
    expect(skillOnCourt($session))->toBe('BBBB');

    $this->get(route('open-play.display'))->assertInertia(fn (Assert $page) => $page
        ->where('display.session.status', 'live')
        ->has('display.courts', 1)
        ->has('display.queue', 1));
});

it('finishes the last games without calling more, until staff keep playing', function () {
    $session = skillSession();
    skillStack($session, 'BBBBBBBB');
    $court = $session->resources()->sole();
    $this->actingAs(skillStaff());

    $this->post(route('open-play.board.last-games', $session));
    $this->post(route('open-play.courts.finish', [$session, $court]), ['team1_score' => 11, 'team2_score' => 4]);

    expect(skillOnCourt($session))->toBe('')
        ->and($session->stackGames()->where('status', MatchStatus::Completed)->count())->toBe(1);

    $this->post(route('open-play.board.start', $session));
    expect(skillOnCourt($session))->toBe('BBBB');
});

it('winds down by itself at the end time', function () {
    $session = skillSession();
    skillStack($session, 'BBBBBBBB');
    $session->update(['ends_at' => now()->subMinute()]);

    app(OpenPlayStackService::class)->finishGame($session->fresh(), $session->resources()->sole(), 11, 4);
    expect(skillOnCourt($session))->toBe('');

    $this->get(route('open-play.display'))
        ->assertInertia(fn (Assert $page) => $page->where('display.session.status', 'last_games'));

    // Nothing would be called, so it can't be started again as it is.
    $this->actingAs(skillStaff())->post(route('open-play.board.start', $session));
    expect($session->fresh()->boardPhase())->toBe(OpenPlayBoardStatus::LastGames);
});

it('ends the session only once games are finished or called off, and keeps the results', function () {
    $session = skillSession();
    skillStack($session, 'BBBBBBBB');
    $service = app(OpenPlayStackService::class);
    $service->finishGame($session, $session->resources()->sole(), 11, 4);
    $this->actingAs(skillStaff());

    $this->post(route('open-play.board.end', $session));
    expect($session->fresh()->board_status)->toBe(OpenPlayBoardStatus::Live);

    $this->post(route('open-play.board.end', $session), ['call_off' => true]);
    expect($session->fresh()->board_status)->toBe(OpenPlayBoardStatus::Ended)
        ->and($session->stackEntries()->where('status', '!=', OpenPlayStackStatus::SittingOut)->count())->toBe(0)
        ->and($session->stackGames()->where('status', MatchStatus::Completed)->count())->toBe(1)
        ->and($session->stackGames()->where('status', MatchStatus::Cancelled)->count())->toBe(1);

    $this->get(route('open-play.display'))->assertInertia(fn (Assert $page) => $page
        ->where('display.session.status', 'ended')
        ->has('display.queue', 0)
        ->has('display.games', 1)
        ->has('display.leaderboards.session', 4));
});

it('lets staff correct a level, in line or sitting out, and calls the group it completes', function () {
    $session = skillSession();
    [$wrong] = skillStack($session, 'BIII');
    expect(skillOnCourt($session))->toBe('');

    $this->actingAs(skillStaff())
        ->patch(route('open-play.players.level.update', [$session, $wrong]), ['skill_level' => 'intermediate'])
        ->assertSessionHasNoErrors();

    expect(Player::query()->find($wrong)->experience_level)->toBe('intermediate')
        ->and(skillOnCourt($session))->toBe('IIII');

    $entry = $session->stackEntries()->where('player_id', $wrong)->sole();
    app(OpenPlayStackService::class)->sitOut($session, $entry);

    $this->patch(route('open-play.players.level.update', [$session, $wrong]), ['skill_level' => 'advanced']);

    expect(Player::query()->find($wrong)->experience_level)->toBe('advanced')
        ->and($entry->fresh()->status)->toBe(OpenPlayStackStatus::SittingOut);
});

it('changes the level of a registered player who has not stacked yet', function () {
    $session = skillSession();
    $player = Player::factory()->create(['experience_level' => 'beginner']);
    OpenPlayRegistration::query()->create([
        'open_play_session_id' => $session->id,
        'player_id' => $player->id,
        'payment_status' => PaymentStatus::Paid,
        'amount' => 0,
    ]);

    $this->actingAs(skillStaff())
        ->patch(route('open-play.players.level.update', [$session, $player]), ['skill_level' => 'intermediate']);

    expect($player->fresh()->experience_level)->toBe('intermediate');
});

it('keeps a professional a professional, and unlocks partners who can no longer play together', function () {
    $session = skillSession();
    [$pro, $one, $two] = skillStack($session, 'PBI');
    $entries = $session->stackEntries()->get()->keyBy('player_id');
    app(OpenPlayStackService::class)->lockPartners($session, $entries[$one], $entries[$two]->id);
    $this->actingAs(skillStaff());

    $this->patch(route('open-play.players.level.update', [$session, $pro]), ['skill_level' => 'advanced']);
    expect(Player::query()->find($pro)->experience_level)->toBe('professional');

    $this->patch(route('open-play.players.level.update', [$session, $two]), ['skill_level' => 'beginner']);
    expect($entries[$one]->fresh()->partner_entry_id)->toBe($entries[$two]->id);

    $this->patch(route('open-play.players.level.update', [$session, $two]), ['skill_level' => 'advanced']);
    expect($entries[$one]->fresh()->partner_entry_id)->toBeNull()
        ->and($entries[$two]->fresh()->partner_entry_id)->toBeNull();
});

it('refuses level changes by players, for strangers, and to unknown levels', function () {
    $session = skillSession();
    [$player] = skillStack($session, 'B');
    $stranger = Player::factory()->create(['experience_level' => 'beginner']);
    $own = Player::query()->find($player)->user;
    $own->assignRole(RoleEnum::Player->value);

    $this->actingAs($own)
        ->patch(route('open-play.players.level.update', [$session, $player]), ['skill_level' => 'advanced'])
        ->assertRedirect(route('bookings.index'));

    $this->actingAs(skillStaff());
    $this->patch(route('open-play.players.level.update', [$session, $stranger]), ['skill_level' => 'advanced']);
    $this->patch(route('open-play.players.level.update', [$session, $player]), ['skill_level' => 'expert'])
        ->assertSessionHasErrors('skill_level');

    expect(Player::query()->find($player)->experience_level)->toBe('beginner')
        ->and($stranger->fresh()->experience_level)->toBe('beginner');
});

it('keeps starting and ending to staff', function () {
    $session = skillSession();
    $member = User::factory()->create(['email_verified_at' => now()]);
    $member->assignRole(RoleEnum::Player->value);

    $this->actingAs($member)->post(route('open-play.board.end', $session), ['call_off' => true]);
    $this->actingAs($member)->post(route('open-play.board.last-games', $session));

    expect($session->fresh()->board_status)->toBe(OpenPlayBoardStatus::Live);
});

/**
 * Player ids on one team of the game on a court.
 *
 * @return list<int>
 */
function skillTeam(OpenPlaySession $session, string $court, int $team): array
{
    return $session->stackGames()
        ->where('status', MatchStatus::InProgress)
        ->where('resource_id', $session->resources()->where('name', $court)->sole()->id)
        ->sole()
        ->players()
        ->where('team', $team)
        ->pluck('player_id')
        ->sort()
        ->values()
        ->all();
}

it('puts every level together when all levels mix, with the fairest teams', function () {
    OpenPlayMatchingSettings::save(['mix_all_levels' => true, 'mix_advanced_intermediate' => false]);
    $session = skillSession();
    [$advanced, $beginner] = skillStack($session, 'ABBB');

    expect(skillOnCourt($session))->toBe('ABBB');

    // The advanced player is on a team of their own with one beginner.
    $team = in_array($advanced, skillTeam($session, 'Court 1', 1), true) ? 1 : 2;
    expect(skillTeam($session, 'Court 1', $team))->toHaveCount(2);
});

it('lets staff lock an advanced player in with a beginner when all levels mix', function () {
    OpenPlayMatchingSettings::save(['mix_all_levels' => true]);
    $session = skillSession(attributes: ['board_status' => OpenPlayBoardStatus::NotStarted]);
    skillStack($session, 'AB');
    [$one, $two] = $session->stackEntries()->orderBy('position')->get()->all();

    app(OpenPlayStackService::class)->lockPartners($session, $one, $two->id);

    expect($one->fresh()->partner_entry_id)->toBe($two->id);
});

it('puts the winners of two courts against each other, ahead of the line', function () {
    OpenPlayMatchingSettings::save(['winners_play_winners' => true]);
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBBBBBBBBB');
    $service = app(OpenPlayStackService::class);
    $court1 = $session->resources()->where('name', 'Court 1')->sole();
    $court2 = $session->resources()->where('name', 'Court 2')->sole();

    $winners1 = skillTeam($session, 'Court 1', 1);
    $winners2 = skillTeam($session, 'Court 2', 2);

    // Court 1's winners wait for another winning team; the line refills Court 1.
    $service->finishGame($session, $court1, 11, 5);

    expect($session->stackEntries()->whereNotNull('won_game_id')->pluck('player_id')->sort()->values()->all())->toBe($winners1)
        ->and(skillOnCourt($session, 'Court 1'))->toBe('BBBB')
        ->and(skillTeam($session, 'Court 1', 1))->not->toContain(...$winners1);

    $board = $service->board($session, forStaff: true);
    expect(collect($board['waiting'])->where('winner', true)->pluck('playerId')->sort()->values()->all())->toBe($winners1);

    // Court 2's winners play them straight away, as the teams they won with.
    $service->finishGame($session, $court2, 4, 11);

    $game = $session->stackGames()->where('status', MatchStatus::InProgress)->where('resource_id', $court2->id)->sole();

    expect($game->winners_match)->toBeTrue()
        ->and(skillTeam($session, 'Court 2', 1))->toBe($winners1)
        ->and(skillTeam($session, 'Court 2', 2))->toBe($winners2)
        ->and($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(0);

    // Winners of a winners' game go back to the line with everyone else.
    $service->finishGame($session, $court2, 11, 9);

    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(0)
        ->and($session->stackGames()->where('status', MatchStatus::InProgress)->where('resource_id', $court2->id)->sole()->winners_match)->toBeFalse();
});

it('returns finished players as winner, loser, winner, loser, fewest games first in each team', function (array $score, int $winningTeam) {
    $session = skillSession();
    skillStack($session, 'BBBB');

    $losingTeam = 3 - $winningTeam;
    [$winnerMore, $winnerFewer] = skillTeam($session, 'Court 1', $winningTeam);
    [$loserMore, $loserFewer] = skillTeam($session, 'Court 1', $losingTeam);

    foreach ([$winnerMore => 5, $winnerFewer => 2, $loserMore => 4, $loserFewer => 1] as $player => $games) {
        $session->stackEntries()->where('player_id', $player)->update(['games_played' => $games]);
    }

    // Already in line: they stay ahead of everyone coming off.
    $waiting = skillStack($session, 'II');

    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), ...$score);

    expect(skillWaiting($session))->toBe([...$waiting, $winnerFewer, $loserFewer, $winnerMore, $loserMore]);
})->with([
    'team 1 wins' => [[11, 5], 1],
    'team 2 wins' => [[7, 11], 2],
]);

it('returns finished players in the order they came on when nobody won', function (array $score) {
    $session = skillSession();
    $players = skillStack($session, 'BBBB');
    $session->stackEntries()->where('player_id', $players[0])->update(['games_played' => 5]);

    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->sole(), ...$score);

    expect(skillWaiting($session))->toBe($players);
})->with(['no score' => [[]], 'a tie' => [[8, 8]]]);

it('returns everyone to the line when a winner left mid-game', function () {
    $session = skillSession();
    skillStack($session, 'BBBB');
    $service = app(OpenPlayStackService::class);
    [$left, $winner] = skillTeam($session, 'Court 1', 1);
    $losers = skillTeam($session, 'Court 1', 2);

    $service->sitOut($session, $session->stackEntries()->where('player_id', $left)->sole());
    $service->finishGame($session, $session->resources()->sole(), 11, 5);

    expect(skillWaiting($session))->toBe([$winner, ...$losers]);
});

it('holds nobody when a game ends without a score, or the rule is off', function () {
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBBBBB');
    $service = app(OpenPlayStackService::class);

    $service->finishGame($session, $session->resources()->where('name', 'Court 1')->sole(), 11, 5);
    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(0);

    OpenPlayMatchingSettings::save(['winners_play_winners' => true]);
    $service->finishGame($session, $session->resources()->where('name', 'Court 2')->sole());
    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(0);
});

it('keeps winners of levels that may not mix apart, and sends a team nobody can face back to the line', function () {
    OpenPlayMatchingSettings::save(['winners_play_winners' => true]);
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBAAAABBBBBBBB');
    $service = app(OpenPlayStackService::class);
    $court1 = $session->resources()->where('name', 'Court 1')->sole();
    $court2 = $session->resources()->where('name', 'Court 2')->sole();

    expect(skillOnCourt($session, 'Court 2'))->toBe('AAAA');
    $advancedWinners = skillTeam($session, 'Court 2', 1);

    $service->finishGame($session, $court2, 11, 0);
    $beginnerWinners1 = skillTeam($session, 'Court 1', 1);
    $service->finishGame($session, $court1, 11, 0);

    // Two winning teams wait, but Advanced and Beginners never play.
    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(4)
        ->and(skillOnCourt($session, 'Court 1'))->toBe('BBBB');

    $beginnerWinners2 = skillTeam($session, 'Court 2', 1);
    $service->finishGame($session, $court2, 11, 0);

    // A new game has gone on each court since the advanced team won, with no
    // one they may play: they rejoin the line. The beginners play each other.
    expect($session->stackEntries()->whereIn('player_id', $advancedWinners)->whereNotNull('won_game_id')->count())->toBe(0)
        ->and(skillTeam($session, 'Court 2', 1))->toBe($beginnerWinners1)
        ->and(skillTeam($session, 'Court 2', 2))->toBe($beginnerWinners2);
});

it('lets go of waiting winners when the rule is turned off', function () {
    OpenPlayMatchingSettings::save(['winners_play_winners' => true]);
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBBBBB');

    app(OpenPlayStackService::class)->finishGame($session, $session->resources()->where('name', 'Court 1')->sole(), 11, 5);
    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(2);

    $this->actingAs(skillStaff())->put(route('open-play.matching.update', $session), [
        ...OpenPlayMatchingSettings::current()->toArray(),
        'winners_play_winners' => false,
    ])->assertSessionHasNoErrors();

    expect($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(0);
});

it('lets whoever waited too long play before a winners match', function () {
    OpenPlayMatchingSettings::save(['winners_play_winners' => true, 'max_wait_minutes' => 10]);
    $session = skillSession(courts: 2);
    $players = skillStack($session, 'BBBBBBBBBBBBBBBB');
    $service = app(OpenPlayStackService::class);
    $court1 = $session->resources()->where('name', 'Court 1')->sole();
    $court2 = $session->resources()->where('name', 'Court 2')->sole();

    $service->finishGame($session, $court1, 11, 5);

    // The last four in line have now waited longer than the venue allows.
    $this->travel(15)->minutes();
    $service->finishGame($session, $court2, 11, 5);

    $game = $session->stackGames()->where('status', MatchStatus::InProgress)->where('resource_id', $court2->id)->sole();

    expect($game->winners_match)->toBeFalse()
        ->and($game->players()->pluck('player_id')->sort()->values()->all())->toBe(array_slice($players, 12))
        // Both winning teams still wait for each other.
        ->and($session->stackEntries()->whereNotNull('won_game_id')->count())->toBe(4);
});

it('skips a player staff mark "not yet", keeping their place, until they are ready', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'BBBBB');
    $first = $players[0];
    $others = array_slice($players, 1);
    $court = $session->resources()->sole();
    $entry = $session->stackEntries()->where('player_id', $first)->sole();
    $staff = skillStaff();

    $this->actingAs($staff)
        ->patch(route('open-play.stack.hold', [$session, $entry]), ['on_hold' => true])
        ->assertSessionHasNoErrors();

    $board = app(OpenPlayStackService::class)->board($session, forStaff: true);
    expect($board['nextUp'][0])->not->toContain($entry->id)
        ->and(collect($board['waiting'])->firstWhere('id', $entry->id)['onHold'])->toBeTrue();

    app(OpenPlayStackService::class)->callNext($session, $court);

    expect($session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->pluck('player_id')->sort()->values()->all())->toBe($others)
        ->and($entry->fresh())->status->toBe(OpenPlayStackStatus::Waiting)->on_hold->toBeTrue();

    $this->actingAs($staff)->patch(route('open-play.stack.hold', [$session, $entry]), ['on_hold' => false]);

    expect($entry->fresh()->on_hold)->toBeFalse();

    // Players can't hold each other back.
    $member = User::factory()->create(['email_verified_at' => now()]);
    $member->assignRole(RoleEnum::Player->value);
    $this->actingAs($member)->patch(route('open-play.stack.hold', [$session, $entry]), ['on_hold' => true]);

    expect($entry->fresh()->on_hold)->toBeFalse();
});

it('draws a game that splits up players who were just in one together', function (bool $mixUp) {
    OpenPlayMatchingSettings::save([
        'auto_assign' => false,
        'mix_up_players' => $mixUp,
        'allow_back_to_back' => true,
        'fewest_games_first' => false,
    ]);
    $session = skillSession();
    $court = $session->resources()->sole();
    $service = app(OpenPlayStackService::class);

    $justPlayed = skillStack($session, 'BBBB');
    $service->callNext($session, $court);
    $service->finishGame($session, $court);
    $fresh = skillStack($session, 'BB');
    $service->callNext($session, $court);

    $teams = [skillTeam($session, 'Court 1', 1), skillTeam($session, 'Court 1', 2)];

    if (! $mixUp) {
        expect(collect($teams)->flatten()->sort()->values()->all())->toBe($justPlayed);

        return;
    }

    // Both new players, each with one of the four who just played.
    foreach ($teams as $team) {
        expect(array_intersect($team, $fresh))->toHaveCount(1);
    }
})->with(['mixed up' => true, 'in line order' => false]);

it('draws each game from the first six in line, and whoever is left out plays the next one', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $service = app(OpenPlayStackService::class);
    $firstDraws = [];

    foreach (range(1, 6) as $round) {
        $session = skillSession(courts: 3);
        $players = skillStack($session, 'BBBBBBBBBBBBBBBB');
        skillAllPlayed($session);
        $promised = [];

        foreach ($session->resources()->orderBy('name')->get() as $index => $court) {
            $line = skillWaiting($session);
            $pool = array_slice($line, 0, 6);
            $service->callNext($session, $court);
            $called = [...skillTeam($session, $court->name, 1), ...skillTeam($session, $court->name, 2)];

            expect(array_diff($called, $pool))->toBe([])
                ->and(array_diff($promised, $called))->toBe([]);

            $promised = array_values(array_diff($pool, $called));

            expect($promised)->toHaveCount(2)
                ->and($session->stackEntries()->whereNotNull('missed_draw_game')->orderBy('position')->pluck('player_id')->all())->toBe($promised)
                ->and(collect($service->board($session)['waiting'])->where('playsNext', true)->pluck('playerId')->all())->toBe($promised);

            if ($index === 0) {
                $firstDraws[] = implode(',', array_keys(array_intersect($players, $called)));
            }
        }
    }

    // A draw, not the same places in line every time.
    expect(count(array_unique($firstDraws)))->toBeGreaterThan(1);
});

it('keeps the place of players left out of the draw ahead of fewer games and long waits', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'max_wait_minutes' => 10]);
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBBB');
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);
    [$court1, $court2] = $session->resources()->orderBy('name')->get()->all();

    $service->callNext($session, $court1);
    $leftOut = skillWaiting($session);
    $session->stackEntries()->whereIn('player_id', $leftOut)->update(['games_played' => 5]);
    $late = skillStack($session, 'BBBBBB');
    $session->stackEntries()->whereIn('player_id', $late)->update(['games_played' => 0, 'games_credit' => 0, 'waiting_since' => now()->subHour()]);

    $service->callNext($session, $court2);

    expect([...skillTeam($session, 'Court 2', 1), ...skillTeam($session, 'Court 2', 2)])->toContain(...$leftOut);
});

it('draws three and leaves out one for singles', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession(courts: 2, attributes: ['team_size' => TeamSize::Singles]);
    $players = skillStack($session, 'BBBBB');
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);
    [$court1, $court2] = $session->resources()->orderBy('name')->get()->all();

    $service->callNext($session, $court1);
    $leftOut = $session->stackEntries()->whereNotNull('missed_draw_game')->pluck('player_id')->all();

    expect($leftOut)->toHaveCount(1)
        ->and(array_slice($players, 0, 3))->toContain($leftOut[0]);

    $service->callNext($session, $court2);

    expect([...skillTeam($session, 'Court 2', 1), ...skillTeam($session, 'Court 2', 2)])->toContain($leftOut[0]);
});

it('promises the next game to the front of the line when staff pick the players', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'BBBBBBBB');
    skillAllPlayed($session);
    $entry = fn (int $index): int => $session->stackEntries()->where('player_id', $players[$index])->value('id');

    app(OpenPlayStackService::class)->assign($session, $session->resources()->sole(), [$entry(0), $entry(1), $entry(2), $entry(7)], override: false);

    expect($session->stackEntries()->whereNotNull('missed_draw_game')->orderBy('position')->pluck('player_id')->all())
        ->toBe([$players[3], $players[4], $players[5]]);
});

it('promises nothing to a player who sat out and came back', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'BBBBBB');
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);
    $service->callNext($session, $session->resources()->sole());

    $entry = $session->stackEntries()->whereNotNull('missed_draw_game')->first();
    $service->sitOut($session, $entry);
    $service->stack($session, $entry->player);

    expect($entry->fresh()->missedDraw())->toBeFalse();
});

it('gives a beginner left out of the draw the next game', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession(courts: 2);
    $players = skillStack($session, 'IIIIBIIBBB');
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);
    [$court1, $court2] = $session->resources()->orderBy('name')->get()->all();
    $beginner = $session->stackEntries()->where('player_id', $players[4])->sole();

    // Only one beginner is in the first six, so the intermediates play.
    $service->callNext($session, $court1);
    expect(skillOnCourt($session, 'Court 1'))->toBe('IIII')
        ->and($beginner->fresh()->missedDraw())->toBeTrue();

    // Two intermediates are left, so the beginner's game is the one to call.
    $service->callNext($session, $court2);
    expect(skillOnCourt($session, 'Court 2'))->toBe('BBBB');
});

it('keeps first games in check-in order, however long anyone has waited', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'mix_intermediate_beginner' => true]);
    $session = skillSession();
    $players = skillStack($session, 'BBAAIIIIBB');
    $service = app(OpenPlayStackService::class);
    $first = $session->stackEntries()->where('player_id', $players[0])->sole();

    // "Not yet", then "Ready" hours later: only their own wait starts over.
    $this->travel(4)->hours();
    $service->hold($session, $first, true);
    $service->hold($session, $first, false);
    $session->update(['ends_at' => now()->addHours(2)]);

    $waiting = collect($service->board($session->fresh())['waiting']);
    expect($waiting->pluck('playerId')->all())->toBe($players)
        ->and($waiting->where('overdue', true)->all())->toBe([]);

    $service->callNext($session->fresh(), $session->resources()->sole());

    // The first in line with the next three who may join: not the Advanced.
    expect([...skillTeam($session, 'Court 1', 1), ...skillTeam($session, 'Court 1', 2)])
        ->toEqualCanonicalizing([$players[0], $players[1], $players[4], $players[5]]);
});

it('never calls the same four again while anyone else can play', function (bool $locked, int $others) {
    OpenPlayMatchingSettings::save(['auto_assign' => false, 'allow_back_to_back' => true]);
    $session = skillSession();
    $players = skillStack($session, str_repeat('B', 4 + $others));
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);
    $court = $session->resources()->sole();
    $four = array_slice($players, 0, 4);
    $entries = $session->stackEntries()->whereIn('player_id', $four)->orderBy('position')->pluck('id')->all();

    if ($locked) {
        skillLock($session, $four[0], $four[1]);
        skillLock($session, $four[2], $four[3]);
    }

    $service->assign($session, $court, $entries, override: false);
    $service->finishGame($session, $court, 11, 7);

    // Even when only these four must play next, they don't play each other again.
    $session->stackEntries()->update(['missed_draw_game' => null]);
    $session->stackEntries()->whereIn('player_id', $four)->update(['missed_draw_game' => 1]);
    $service->callNext($session, $court);

    $called = collect([...skillTeam($session, 'Court 1', 1), ...skillTeam($session, 'Court 1', 2)])->sort()->values()->all();

    expect($called === $four)->toBe($others === 0);
})->with([
    'locked-in pairs' => [true, 2],
    'no pairs' => [false, 2],
    'nobody else here' => [true, 0],
]);

it('calls whoever missed a draw first before others who missed one later', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    $players = skillStack($session, 'IIIIIIBBBB');
    skillAllPlayed($session);
    $missed = fn (int $index, int $game) => $session->stackEntries()->where('player_id', $players[$index])->update(['missed_draw_game' => $game]);
    $missed(0, 5);
    $missed(9, 4);

    app(OpenPlayStackService::class)->callNext($session, $session->resources()->sole());

    expect(skillOnCourt($session))->toBe('BBBB');
});

it('calls first games in check-in order, and draws only once they are done', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession(courts: 2);
    $players = skillStack($session, 'BBBBBBBBBB');
    $service = app(OpenPlayStackService::class);
    [$court1, $court2] = $session->resources()->orderBy('name')->get()->all();
    $onCourt = fn (string $court): array => collect([...skillTeam($session, $court, 1), ...skillTeam($session, $court, 2)])->sort()->values()->all();

    $service->callNext($session, $court1);
    $service->callNext($session, $court2);

    expect($onCourt('Court 1'))->toBe(array_slice($players, 0, 4))
        ->and($onCourt('Court 2'))->toBe(array_slice($players, 4, 4))
        // Nothing was drawn, so nobody missed a draw.
        ->and($session->stackEntries()->whereNotNull('missed_draw_game')->count())->toBe(0);

    // The last two to check in go on, with two drawn from the four who are back.
    $service->finishGame($session, $court1, 11, 5);
    OpenPlayStackEntry::query()->update(['rests_through_game' => null]);
    $service->callNext($session, $court1);

    expect($onCourt('Court 1'))->toContain($players[8], $players[9])
        ->and(array_intersect($onCourt('Court 1'), array_slice($players, 0, 4)))->toHaveCount(2)
        ->and($session->stackEntries()->whereNotNull('missed_draw_game')->count())->toBe(2);
});

it('shows every free court the game it will get, whichever are called first', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession(courts: 2);
    skillStack($session, 'BBBBBBBBBBBB');
    skillAllPlayed($session);
    $service = app(OpenPlayStackService::class);

    $shown = $service->board($session)['nextUp'];
    $service->callNext($session, $session->resources()->orderBy('name')->first());

    expect($shown)->toHaveCount(2)
        ->and($service->board($session)['nextUp'][0])->toBe($shown[1]);
});

it('calls the very teams the board shows as next up', function () {
    OpenPlayMatchingSettings::save(['auto_assign' => false]);
    $session = skillSession();
    skillStack($session, 'AIBBIA');
    $court = $session->resources()->sole();
    $service = app(OpenPlayStackService::class);

    $shown = $service->board($session, forStaff: true)['nextUp'][0];
    $service->callNext($session, $court);

    $ids = fn (int $team): array => $session->stackEntries()
        ->whereIn('player_id', skillTeam($session, 'Court 1', $team))
        ->pluck('id')->sort()->values()->all();

    expect(collect(array_slice($shown, 0, 2))->sort()->values()->all())->toBe($ids(1))
        ->and(collect(array_slice($shown, 2))->sort()->values()->all())->toBe($ids(2));
});

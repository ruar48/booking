<?php

namespace App\Services\OpenPlay;

use App\Enums\SkillLevel;
use App\Models\OpenPlayStackEntry;
use App\Support\OpenPlayMatchingSettings;
use Closure;
use Illuminate\Support\Collection;

/**
 * Decides who from the paddle stack plays together, and on which team. Reads
 * the line it is given and changes nothing: OpenPlayStackService owns the
 * queue and the courts.
 *
 * Unless every level may mix (see OpenPlayMatchingSettings::$mixAllLevels),
 * players only ever move down a level, and only one: a mixed game belongs to
 * the lower of its two levels, so the players moving down can be at most half
 * of it. The line arrives already sorted, and only with players who may be
 * called. Within a level its order is kept.
 *
 * With players mixed up (see OpenPlayMatchingSettings::$mixUpPlayers), the
 * game is drawn from the front of the line instead (see draw()). Otherwise it
 * is built around whoever is first in line, with the next players
 * who may join them — or, when same level comes first, with their own level if
 * it can fill the court. Only when no fair game includes them does the next
 * person in line get to lead one.
 *
 * Locked-in partners are called together and on the same team, so a pair is
 * one unit of the line; a pair that isn't all there isn't called at all.
 *
 * Every entry passed in must have its player loaded.
 */
class PaddleMatchmaker
{
    /**
     * How many groups may be called past a waiting player before the next
     * game they are allowed to play in has to include them.
     */
    public const MAX_SKIPS = 3;

    /**
     * The group to call next, split into its two teams, or null when nobody
     * in line makes up a fair game.
     *
     * Anyone overdue (see isOverdue()) leads first, longest waiting first.
     * With players mixed up the group is drawn instead: see draw().
     * With players mixed up, the game is drawn from the front of the line
     * rather than strictly in its order, preferring people who weren't just
     * in the same game.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @param  int  $size  Players per court.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function next(Collection $waiting, int $size, OpenPlayMatchingSettings $settings, RecentGames $recent = new RecentGames): ?array
    {
        $waiting = $this->wholePairs($waiting, $size);

        if ($settings->mixUpPlayers) {
            return $this->draw($waiting, $size, $settings, $recent);
        }

        $candidates = $this->candidates($waiting, $this->groups($this->lines($this->units($waiting, $size)), $size), $settings);

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        [$overdue, $others] = $waiting->partition(fn (OpenPlayStackEntry $entry): bool => $this->isOverdue($entry, $settings));
        $overdue = $overdue->sortBy(fn (OpenPlayStackEntry $entry): int => $entry->waiting_since?->getTimestamp() ?? PHP_INT_MAX);

        foreach ($overdue->concat($others) as $leader) {
            foreach ($candidates as $candidate) {
                if (in_array($leader, $candidate['entries'], true)) {
                    return $candidate['teams'];
                }
            }
        }

        return null;
    }

    /**
     * Who the next game is drawn from when players are mixed up: the first
     * six in line for doubles, three for singles. Players nobody in line may
     * play with right now don't take a place, and a locked-in pair that would
     * go over the limit waits for the next draw.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @return Collection<int, OpenPlayStackEntry>
     */
    public function drawPool(Collection $waiting, int $size, OpenPlayMatchingSettings $settings): Collection
    {
        $units = $this->units($this->inDrawOrder($this->wholePairs($waiting, $size), $settings), $size);
        $playable = [];

        foreach ($this->groups($this->lines($units), $size) as $group) {
            $teams = $this->split($group);

            if ($teams !== null && $this->refusal($teams, $settings, override: false) === null) {
                foreach ($this->units(collect($group), $size) as $unit) {
                    $playable[$this->unitLevels($unit)] = true;
                }
            }
        }

        $places = $size + intdiv($size, 2);
        $pool = collect();

        foreach ($units as $unit) {
            if (! isset($playable[$this->unitLevels($unit)])) {
                continue;
            }

            if ($pool->count() + count($unit) > $places) {
                break;
            }

            $pool->push(...$unit);
        }

        return $pool;
    }

    /**
     * The groups that would be called if this many courts came free now.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @return list<list<OpenPlayStackEntry>>
     */
    public function plan(Collection $waiting, int $size, int $courts, OpenPlayMatchingSettings $settings, RecentGames $recent = new RecentGames): array
    {
        $groups = [];

        while (count($groups) < $courts && ($teams = $this->next($waiting, $size, $settings, $recent)) !== null) {
            $group = array_merge(...$teams);
            $groups[] = $group;
            $waiting = $waiting->reject(fn (OpenPlayStackEntry $entry): bool => in_array($entry, $group, true))->values();
        }

        return $groups;
    }

    /**
     * Whether a waiting player must be in the next game they may play: passed
     * over too often, or waiting longer than the venue allows.
     */
    public function isOverdue(OpenPlayStackEntry $entry, OpenPlayMatchingSettings $settings): bool
    {
        if ($entry->times_skipped >= self::MAX_SKIPS) {
            return true;
        }

        return $settings->maxWaitMinutes > 0
            && $entry->waiting_since !== null
            && $entry->waiting_since->lte(now()->subMinutes($settings->maxWaitMinutes));
    }

    /**
     * The next winners' game: the two winning teams waiting longest that may
     * play each other, as they won — the teams are never reshuffled. Null
     * when no two of them may.
     *
     * @param  list<list<OpenPlayStackEntry>>  $teams  Whole winning teams, longest waiting first.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function winnersMatch(array $teams, OpenPlayMatchingSettings $settings): ?array
    {
        foreach ($teams as $index => $one) {
            foreach (array_slice($teams, $index + 1) as $two) {
                if ($this->refusal([$one, $two], $settings, override: false) === null) {
                    return [$one, $two];
                }
            }
        }

        return null;
    }

    /**
     * Why staff may not put these teams on a court together, or null when they
     * may. An override lifts the mixing rules, but never the last one:
     * Advanced players and Beginners don't share a game — unless every level
     * may mix.
     *
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    public function refusal(array $teams, OpenPlayMatchingSettings $settings, bool $override): ?string
    {
        if ($settings->mixAllLevels) {
            return null;
        }

        $entries = array_merge(...$teams);
        $ranks = array_map(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank(), $entries);
        $top = max($ranks);
        $bottom = min($ranks);

        if ($top - $bottom > 1) {
            return __('Advanced players can never be placed in a game with Beginners.');
        }

        if ($override || $top === $bottom) {
            return null;
        }

        [$high, $low] = $bottom === SkillLevel::Intermediate->rank()
            ? [SkillLevel::Advanced, SkillLevel::Intermediate]
            : [SkillLevel::Intermediate, SkillLevel::Beginner];

        if (! $this->mixes($high, $settings)) {
            return __(':high and :low mixing is turned off.', ['high' => $high->label(), 'low' => $low->label()]);
        }

        if (count(array_keys($ranks, $top, true)) > intdiv(count($ranks), 2)) {
            return __('That would move :low players up into a :high game.', ['high' => $high->label(), 'low' => $low->label()]);
        }

        if ($this->levelGap($teams) > $settings->maxTeamGap) {
            return __('Those teams are too uneven.');
        }

        return null;
    }

    /**
     * The fairest two teams from a group: closest by skill level, then by
     * skill rating. Locked-in partners share a team, and players whose team was
     * chosen for them stay on it; null when that can't be done.
     *
     * With players mixed up ($recent given), teams closest by level are drawn
     * at random instead, avoiding partners from the last game.
     *
     * @param  list<OpenPlayStackEntry>  $entries
     * @param  array<int, int>  $chosen  Team 1 or 2, by entry id.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function split(array $entries, array $chosen = [], ?RecentGames $recent = null): ?array
    {
        if (count($entries) === 4) {
            [$a, $b, $c, $d] = $entries;
            $splits = array_filter(
                [[[$a, $b], [$c, $d]], [[$a, $c], [$b, $d]], [[$a, $d], [$b, $c]]],
                fn (array $teams): bool => ! $this->separatesPartners($teams),
            );
        } else {
            $half = intdiv(count($entries), 2);
            $splits = [[array_slice($entries, 0, $half), array_slice($entries, $half)]];
        }

        if ($chosen !== []) {
            $splits = array_filter(
                [...$splits, ...array_map(array_reverse(...), $splits)],
                fn (array $teams): bool => collect($teams)->every(
                    fn (array $team, int $index): bool => collect($team)->every(
                        fn (OpenPlayStackEntry $entry): bool => ($chosen[$entry->id] ?? $index + 1) === $index + 1,
                    ),
                ),
            );
        }

        if ($recent !== null) {
            // The sort is stable: ties stay in this random order.
            $splits = $recent->shuffle(array_values($splits), $entries);
            usort($splits, fn (array $one, array $two): int => [$this->levelGap($one), $recent->repeatPartners($one)]
                <=> [$this->levelGap($two), $recent->repeatPartners($two)]);

            return $splits[0] ?? null;
        }

        usort($splits, fn (array $one, array $two): int => [$this->levelGap($one), $this->ratingGap($one)]
            <=> [$this->levelGap($two), $this->ratingGap($two)]);

        return $splits[0] ?? null;
    }

    /**
     * A game drawn at random from the front of the line (see drawPool()).
     *
     * Whoever was in a draw but not picked is in this game, as many of them as
     * may play together, the first to miss out above all; then whoever is
     * overdue. First games aren't drawn: players who haven't played yet go on
     * in the order they checked in. Among the games left, same level goes
     * first when that is the rule, and then the fewest people who were just in
     * a game together. The rest is the draw.
     *
     * When nobody at the front makes up a fair game, the first in line who
     * can plays with the next players who may join them.
     *
     * The same four as someone's last game are never called again while any
     * other fair game can be: not even for whoever must play next, and not
     * when locked-in partners keep coming back to the line together.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Whole pairs only.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    private function draw(Collection $waiting, int $size, OpenPlayMatchingSettings $settings, RecentGames $recent): ?array
    {
        $waiting = $this->inDrawOrder($waiting, $settings);
        $pool = $this->drawPool($waiting, $size, $settings);

        $drawn = $this->candidates($pool, $this->combinations($this->units($pool, $size), $size), $settings, $recent);
        $inLine = $this->candidates($waiting, $this->groups($this->lines($this->units($waiting, $size)), $size), $settings, $recent);

        $fresh = fn (array $candidate): bool => ! $recent->sameGame($candidate['entries']);

        if (array_filter([...$drawn, ...$inLine], $fresh) !== []) {
            $drawn = array_values(array_filter($drawn, $fresh));
            $inLine = array_values(array_filter($inLine, $fresh));
        }

        $isPromised = fn (OpenPlayStackEntry $entry): bool => $entry->missedDraw();
        $firstGame = fn (OpenPlayStackEntry $entry): bool => $entry->games_played === 0;
        $first = $pool->first(fn (OpenPlayStackEntry $entry): bool => ! $entry->missedDraw());
        $lead = $first !== null && ($firstGame($first) || $this->isOverdue($first, $settings)) ? $first : null;
        $places = $waiting->pluck('id')->flip();

        $rank = function (array $candidate) use ($isPromised, $lead, $firstGame, $places, $size): array {
            $checkIns = array_map(fn (OpenPlayStackEntry $entry): int => $places[$entry->id], array_filter($candidate['entries'], $firstGame));
            [$mixed, $gap, $repeats] = $candidate['order'];

            return [
                -count(array_filter($candidate['entries'], $isPromised)),
                $lead !== null && in_array($lead, $candidate['entries'], true) ? 0 : 1,
                $mixed,
                $gap,
                ...array_pad(array_values($checkIns), $size, PHP_INT_MAX),
                $repeats,
            ];
        };

        $leaders = $waiting->filter($isPromised)->push($lead)->concat($pool->filter($firstGame))->filter();

        foreach ($leaders as $leader) {
            $with = fn (array $candidate): bool => in_array($leader, $candidate['entries'], true);
            $games = array_filter($drawn, $with);

            // Same level first: their own level may be further back in line.
            if ($games === [] || $settings->prioritizeSameLevel) {
                $games = [...$games, ...array_filter($inLine, $with)];
            }

            if ($games !== []) {
                return $this->pick($games, $rank, $pool, $recent);
            }
        }

        $sameLevel = array_filter($drawn, fn (array $candidate): bool => ! $candidate['mixed']);

        if ($drawn !== [] && (! $settings->prioritizeSameLevel || $sameLevel !== [])) {
            return $this->pick($drawn, $rank, $pool, $recent);
        }

        foreach ($waiting as $leader) {
            $games = array_filter([...$inLine, ...$drawn], fn (array $candidate): bool => in_array($leader, $candidate['entries'], true));

            if ($games !== []) {
                return $this->pick($games, $rank, $pool, $recent);
            }
        }

        return null;
    }

    /**
     * One of the best-ranked games, at random.
     *
     * @param  non-empty-array<array{entries: list<OpenPlayStackEntry>, teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, mixed: bool, order: list<int>}>  $games
     * @param  Closure(array<string, mixed>): list<int>  $rank
     * @param  Collection<int, OpenPlayStackEntry>  $pool
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}
     */
    private function pick(array $games, Closure $rank, Collection $pool, RecentGames $recent): array
    {
        $best = min(array_map($rank, $games));
        $tied = array_values(array_filter($games, fn (array $game): bool => $rank($game) === $best));

        return $recent->shuffle($tied, $pool->all())[0]['teams'];
    }

    /**
     * The line in drawOrder().
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function inDrawOrder(Collection $waiting, OpenPlayMatchingSettings $settings): Collection
    {
        return $waiting->sortBy($this->drawOrder($waiting, $settings))->values();
    }

    /**
     * What to sort the line by for a draw: left out of a draw first, the
     * earliest draw first; then passed over too often; then waiting too long,
     * longest first; then everyone else as they stand in line.
     *
     * Players yet to play their first game stay in check-in order among
     * themselves: once one of them has waited too long, they all move up.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return Closure(OpenPlayStackEntry): array{int, int}
     */
    public function drawOrder(Collection $waiting, OpenPlayMatchingSettings $settings): Closure
    {
        $since = fn (OpenPlayStackEntry $entry): int => $entry->waiting_since?->getTimestamp() ?? PHP_INT_MAX;
        $firstGamesSince = $waiting
            ->filter(fn (OpenPlayStackEntry $entry): bool => $entry->games_played === 0 && $this->isOverdue($entry, $settings))
            ->min($since);

        return fn (OpenPlayStackEntry $entry): array => match (true) {
            $entry->missedDraw() => [0, $entry->missed_draw_game],
            $entry->times_skipped >= self::MAX_SKIPS => [1, 0],
            $entry->games_played === 0 => $firstGamesSince !== null ? [2, $firstGamesSince] : [3, 0],
            $this->isOverdue($entry, $settings) => [2, $since($entry)],
            default => [3, 0],
        };
    }

    /**
     * The fair games among these groups. "order" sorts a player's best one
     * first: same level before mixed and then the most even teams (when same
     * level comes first), then, for a draw ($recent given), the fewest people
     * who were just in a game together; otherwise the fewest games played
     * (when that is the rule), then place in line.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @param  list<list<OpenPlayStackEntry>>  $groups
     * @return list<array{entries: list<OpenPlayStackEntry>, teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, mixed: bool, order: list<int>}>
     */
    private function candidates(Collection $waiting, array $groups, OpenPlayMatchingSettings $settings, ?RecentGames $recent = null): array
    {
        $places = $waiting->values()->mapWithKeys(fn (OpenPlayStackEntry $entry, int $place): array => [$entry->id => $place])->all();
        $candidates = [];

        foreach ($groups as $group) {
            $entries = collect($group)->sortBy(fn (OpenPlayStackEntry $entry): int => $places[$entry->id])->values();
            $teams = $this->split($entries->all(), [], $recent);

            if ($teams === null || $this->refusal($teams, $settings, override: false) !== null) {
                continue;
            }

            $mixed = $entries->unique(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank())->count() > 1;

            $candidates[] = [
                'entries' => $entries->all(),
                'teams' => $teams,
                'mixed' => $mixed,
                'order' => [
                    $settings->prioritizeSameLevel && $mixed ? 1 : 0,
                    $settings->prioritizeSameLevel ? $this->levelGap($teams) : 0,
                    ...($recent !== null ? [$recent->repeats($entries->all())] : [
                        $settings->fewestGamesFirst ? $entries->sum(fn (OpenPlayStackEntry $entry): int => $entry->queueCount($settings->averageLatecomers)) : 0,
                        ...$entries->map(fn (OpenPlayStackEntry $entry): int => $places[$entry->id])->all(),
                    ]),
                ],
            ];
        }

        return $candidates;
    }

    /**
     * The line in units of a player or a locked-in pair, front first.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Whole pairs only.
     * @return list<list<OpenPlayStackEntry>>
     */
    private function units(Collection $waiting, int $size): array
    {
        $byId = $waiting->keyBy('id');
        $placed = [];
        $units = [];

        foreach ($waiting as $entry) {
            if (isset($placed[$entry->id])) {
                continue;
            }

            $partner = $this->pairsUp($size) && $entry->partner_entry_id !== null ? $byId->get($entry->partner_entry_id) : null;
            $unit = array_values(array_filter([$entry, $partner]));

            foreach ($unit as $member) {
                $placed[$member->id] = true;
            }

            $units[] = $unit;
        }

        return $units;
    }

    /**
     * The line by level: single players of each level, and pairs of each two
     * levels.
     *
     * @param  list<list<OpenPlayStackEntry>>  $units
     * @return list<list<list<OpenPlayStackEntry>>>
     */
    private function lines(array $units): array
    {
        $lines = [];

        foreach ($units as $unit) {
            $lines[$this->unitLevels($unit)][] = $unit;
        }

        return array_values($lines);
    }

    /**
     * The level of a player, or the two levels of a pair.
     *
     * @param  list<OpenPlayStackEntry>  $unit
     */
    private function unitLevels(array $unit): string
    {
        $ranks = array_map(fn (OpenPlayStackEntry $member): int => $this->level($member)->rank(), $unit);
        sort($ranks);

        return implode('+', $ranks);
    }

    /**
     * Every way to fill a court from these units, whatever their order.
     *
     * @param  list<list<OpenPlayStackEntry>>  $units
     * @return list<list<OpenPlayStackEntry>>
     */
    private function combinations(array $units, int $size): array
    {
        if ($size === 0) {
            return [[]];
        }

        $groups = [];

        foreach ($units as $index => $unit) {
            if (count($unit) > $size) {
                continue;
            }

            foreach ($this->combinations(array_slice($units, $index + 1), $size - count($unit)) as $rest) {
                $groups[] = [...$unit, ...$rest];
            }
        }

        return $groups;
    }

    /**
     * Every way to fill a court from the front of these lines.
     *
     * @param  list<list<list<OpenPlayStackEntry>>>  $lines
     * @return list<list<OpenPlayStackEntry>>
     */
    private function groups(array $lines, int $size): array
    {
        if ($size === 0) {
            return [[]];
        }

        if ($lines === []) {
            return [];
        }

        $line = array_shift($lines);
        $groups = [];

        for ($units = 0; $units <= count($line); $units++) {
            $taken = array_merge(...array_slice($line, 0, $units));

            if (count($taken) > $size) {
                break;
            }

            foreach ($this->groups($lines, $size - count($taken)) as $rest) {
                $groups[] = [...$taken, ...$rest];
            }
        }

        return $groups;
    }

    /**
     * Leaves out anyone whose locked-in partner isn't in line with them.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function wholePairs(Collection $waiting, int $size): Collection
    {
        if (! $this->pairsUp($size)) {
            return $waiting;
        }

        $ids = $waiting->pluck('id');

        return $waiting
            ->filter(fn (OpenPlayStackEntry $entry): bool => $entry->partner_entry_id === null || $ids->contains($entry->partner_entry_id))
            ->values();
    }

    /** Partners only mean something with two players a side. */
    private function pairsUp(int $size): bool
    {
        return $size === 4;
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    private function separatesPartners(array $teams): bool
    {
        $otherTeam = array_map(fn (OpenPlayStackEntry $entry): int => $entry->id, $teams[1]);

        return collect($teams[0])->contains(fn (OpenPlayStackEntry $entry): bool => in_array($entry->partner_entry_id, $otherTeam, true));
    }

    /** Whether players of this level may move down a level to play. */
    private function mixes(SkillLevel $high, OpenPlayMatchingSettings $settings): bool
    {
        return match ($high) {
            SkillLevel::Advanced => $settings->mixAdvancedIntermediate,
            SkillLevel::Intermediate => $settings->mixIntermediateBeginner,
            SkillLevel::Beginner => false,
        };
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    private function levelGap(array $teams): int
    {
        $sum = fn (array $team): int => array_sum(array_map(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank(), $team));

        return abs($sum($teams[0]) - $sum($teams[1]));
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    private function ratingGap(array $teams): int
    {
        $sum = fn (array $team): int => array_sum(array_map(fn (OpenPlayStackEntry $entry): int => (int) $entry->player->skill_rating, $team));

        return abs($sum($teams[0]) - $sum($teams[1]));
    }

    private function level(OpenPlayStackEntry $entry): SkillLevel
    {
        return $entry->player->skillLevel();
    }
}

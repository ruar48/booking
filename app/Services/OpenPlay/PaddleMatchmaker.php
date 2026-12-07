<?php

namespace App\Services\OpenPlay;

use App\Enums\SkillLevel;
use App\Models\OpenPlayStackEntry;
use App\Support\OpenPlayMatchingSettings;
use Illuminate\Support\Collection;

/**
 * Decides who from the paddle stack plays together, and on which team. Reads
 * the line it is given and changes nothing: OpenPlayStackService owns the
 * queue and the courts.
 *
 * Unless every level may mix (see OpenPlayMatchingSettings::$mixAllLevels),
 * players only ever move down a level, and only one: a mixed game belongs to
 * the lower of its two levels, so the players moving down can be at most half
 * of it. Within a level the order of the line is never changed: it arrives
 * already sorted, and only with players who may be called.
 *
 * The game is built around whoever is first in line, with the next players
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
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @param  int  $size  Players per court.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function next(Collection $waiting, int $size, OpenPlayMatchingSettings $settings): ?array
    {
        $waiting = $this->wholePairs($waiting, $size);
        $candidates = $this->candidates($waiting, $size, $settings);

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        [$overdue, $others] = $waiting->partition(fn (OpenPlayStackEntry $entry): bool => $entry->times_skipped >= self::MAX_SKIPS);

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
     * The groups that would be called if this many courts came free now.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @return list<list<OpenPlayStackEntry>>
     */
    public function plan(Collection $waiting, int $size, int $courts, OpenPlayMatchingSettings $settings): array
    {
        $groups = [];

        while (count($groups) < $courts && ($teams = $this->next($waiting, $size, $settings)) !== null) {
            $group = array_merge(...$teams);
            $groups[] = $group;
            $waiting = $waiting->reject(fn (OpenPlayStackEntry $entry): bool => in_array($entry, $group, true))->values();
        }

        return $groups;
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
     * @param  list<OpenPlayStackEntry>  $entries
     * @param  array<int, int>  $chosen  Team 1 or 2, by entry id.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function split(array $entries, array $chosen = []): ?array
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

        usort($splits, fn (array $one, array $two): int => [$this->levelGap($one), $this->ratingGap($one)]
            <=> [$this->levelGap($two), $this->ratingGap($two)]);

        return $splits[0] ?? null;
    }

    /**
     * Every fair game the line can make up, always from the front of each
     * level's own line. "order" sorts a player's best one first: same level before
     * mixed and then the most even teams (when same level comes first), then
     * the fewest games played (when that is the rule), then place in line.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return list<array{entries: list<OpenPlayStackEntry>, teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, order: list<int>}>
     */
    private function candidates(Collection $waiting, int $size, OpenPlayMatchingSettings $settings): array
    {
        $places = $waiting->values()->mapWithKeys(fn (OpenPlayStackEntry $entry, int $place): array => [$entry->id => $place])->all();
        $candidates = [];

        foreach ($this->groups($this->lines($waiting, $size), $size) as $group) {
            $entries = collect($group)->sortBy(fn (OpenPlayStackEntry $entry): int => $places[$entry->id])->values();
            $teams = $this->split($entries->all());

            if ($teams === null || $this->refusal($teams, $settings, override: false) !== null) {
                continue;
            }

            $mixed = $entries->unique(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank())->count() > 1;

            $candidates[] = [
                'entries' => $entries->all(),
                'teams' => $teams,
                'order' => [
                    $settings->prioritizeSameLevel && $mixed ? 1 : 0,
                    $settings->prioritizeSameLevel ? $this->levelGap($teams) : 0,
                    $settings->fewestGamesFirst ? $entries->sum(fn (OpenPlayStackEntry $entry): int => $entry->queueCount($settings->averageLatecomers)) : 0,
                    ...$entries->map(fn (OpenPlayStackEntry $entry): int => $places[$entry->id])->all(),
                ],
            ];
        }

        return $candidates;
    }

    /**
     * The line by level, in units of a player or a locked-in pair: single
     * players of each level, and pairs of each two levels.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Whole pairs only.
     * @return list<list<list<OpenPlayStackEntry>>>
     */
    private function lines(Collection $waiting, int $size): array
    {
        $byId = $waiting->keyBy('id');
        $placed = [];
        $lines = [];

        foreach ($waiting as $entry) {
            if (isset($placed[$entry->id])) {
                continue;
            }

            $partner = $this->pairsUp($size) && $entry->partner_entry_id !== null ? $byId->get($entry->partner_entry_id) : null;
            $unit = array_values(array_filter([$entry, $partner]));
            $ranks = array_map(fn (OpenPlayStackEntry $member): int => $this->level($member)->rank(), $unit);
            sort($ranks);

            foreach ($unit as $member) {
                $placed[$member->id] = true;
            }

            $lines[implode('+', $ranks)][] = $unit;
        }

        return array_values($lines);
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

<?php

namespace App\Support;

use App\Models\Setting;

/**
 * How paddle stacking picks who plays together. One set of rules for the
 * whole venue, kept in the settings table.
 */
final readonly class OpenPlayMatchingSettings
{
    private const GROUP = 'open_play';

    private const KEY = 'matching';

    public function __construct(
        /** Advanced players may join Intermediate games. */
        public bool $mixAdvancedIntermediate = true,
        /** Intermediate players may join Beginner games. */
        public bool $mixIntermediateBeginner = false,
        /**
         * Mix levels only when the next player's own level can't fill the
         * court. Off: the next players in line who may play together.
         */
        public bool $prioritizeSameLevel = false,
        /** How many skill levels one team may outweigh the other by, in total. */
        public int $maxTeamGap = 1,
        /**
         * Call the next group as soon as a court is free. Off: stacking only
         * puts players in line, and staff choose who goes on each court.
         */
        public bool $autoAssign = false,
        /** Staff may pick who goes on a free court. */
        public bool $allowManualAssignment = true,
        /** Staff may break the mixing rules, or replace a group already called. */
        public bool $allowOverride = true,
        /** Call whoever has played least before whoever has waited longest. */
        public bool $fewestGamesFirst = true,
        /** Let players go straight back on, without resting for a game. */
        public bool $allowBackToBack = false,
        /** Count latecomers as having played their level's average. Off: real games only. */
        public bool $averageLatecomers = false,
        /**
         * Any level may play with any other, Advanced with Beginners too.
         * Teams are still split as evenly as they can be. Overrides the other
         * mixing rules and the team gap.
         */
        public bool $mixAllLevels = false,
        /**
         * A team that wins stays together and faces the next team to win on
         * another court, ahead of the line. Winners of that game go back to
         * the line.
         */
        public bool $winnersPlayWinners = false,
        /**
         * Whoever has waited this many minutes plays in the next game they
         * may, ahead of everyone — winners waiting too. 0: no limit.
         */
        public int $maxWaitMinutes = 20,
        /**
         * Keep groups changing: draw each game from the first six in line
         * (for doubles), preferring players who weren't just in the same
         * game, and whoever isn't picked plays in the next one. First games
         * go by check-in order instead. Teams are drawn too, avoiding last game's partners. Off: the next players in
         * line, on the most even teams.
         */
        public bool $mixUpPlayers = true,
    ) {}

    public static function current(): self
    {
        $saved = Setting::query()
            ->where('group', self::GROUP)
            ->where('key', self::KEY)
            ->value('value');

        $saved = is_array($saved) ? $saved : [];
        $defaults = new self;

        return new self(
            mixAdvancedIntermediate: (bool) ($saved['mix_advanced_intermediate'] ?? $defaults->mixAdvancedIntermediate),
            mixIntermediateBeginner: (bool) ($saved['mix_intermediate_beginner'] ?? $defaults->mixIntermediateBeginner),
            prioritizeSameLevel: (bool) ($saved['prioritize_same_level'] ?? $defaults->prioritizeSameLevel),
            maxTeamGap: (int) ($saved['max_team_gap'] ?? $defaults->maxTeamGap),
            autoAssign: (bool) ($saved['auto_assign'] ?? $defaults->autoAssign),
            allowManualAssignment: (bool) ($saved['allow_manual_assignment'] ?? $defaults->allowManualAssignment),
            allowOverride: (bool) ($saved['allow_override'] ?? $defaults->allowOverride),
            fewestGamesFirst: (bool) ($saved['fewest_games_first'] ?? $defaults->fewestGamesFirst),
            allowBackToBack: (bool) ($saved['allow_back_to_back'] ?? $defaults->allowBackToBack),
            averageLatecomers: (bool) ($saved['average_latecomers'] ?? $defaults->averageLatecomers),
            mixAllLevels: (bool) ($saved['mix_all_levels'] ?? $defaults->mixAllLevels),
            winnersPlayWinners: (bool) ($saved['winners_play_winners'] ?? $defaults->winnersPlayWinners),
            maxWaitMinutes: (int) ($saved['max_wait_minutes'] ?? $defaults->maxWaitMinutes),
            mixUpPlayers: (bool) ($saved['mix_up_players'] ?? $defaults->mixUpPlayers),
        );
    }

    /**
     * @param  array<string, bool|int>  $values  As validated, in toArray()'s shape.
     */
    public static function save(array $values): void
    {
        Setting::query()->updateOrCreate(
            ['group' => self::GROUP, 'key' => self::KEY],
            ['value' => [...self::current()->toArray(), ...$values]],
        );
    }

    /**
     * @return array<string, bool|int>
     */
    public function toArray(): array
    {
        return [
            'mix_advanced_intermediate' => $this->mixAdvancedIntermediate,
            'mix_intermediate_beginner' => $this->mixIntermediateBeginner,
            'prioritize_same_level' => $this->prioritizeSameLevel,
            'max_team_gap' => $this->maxTeamGap,
            'auto_assign' => $this->autoAssign,
            'allow_manual_assignment' => $this->allowManualAssignment,
            'allow_override' => $this->allowOverride,
            'fewest_games_first' => $this->fewestGamesFirst,
            'allow_back_to_back' => $this->allowBackToBack,
            'average_latecomers' => $this->averageLatecomers,
            'mix_all_levels' => $this->mixAllLevels,
            'winners_play_winners' => $this->winnersPlayWinners,
            'max_wait_minutes' => $this->maxWaitMinutes,
            'mix_up_players' => $this->mixUpPlayers,
        ];
    }
}

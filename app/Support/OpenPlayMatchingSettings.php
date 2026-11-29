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
        /** Mix levels only when no level can fill a court on its own. */
        public bool $prioritizeSameLevel = true,
        /** How many skill levels one team may outweigh the other by, in total. */
        public int $maxTeamGap = 1,
        /** Call the next group as soon as a court is free. */
        public bool $autoAssign = true,
        /** Staff may pick who goes on a free court. */
        public bool $allowManualAssignment = true,
        /** Staff may break the mixing rules, or replace a group already called. */
        public bool $allowOverride = true,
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
        ];
    }
}

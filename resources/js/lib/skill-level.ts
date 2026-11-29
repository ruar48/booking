/** Mirror of App\Enums\SkillLevel, lowest first. */
export const skillLevels = ['beginner', 'intermediate', 'advanced'] as const;

export type SkillLevel = (typeof skillLevels)[number];

export const skillLevelLabels: Record<SkillLevel, string> = {
    beginner: 'Beginner',
    intermediate: 'Intermediate',
    advanced: 'Advanced',
};

/** "Intermediate", or "Advanced / Intermediate Mixed" when a game has two levels. */
export function gameLevelLabel(levels: SkillLevel[]): string {
    const names = levels.map((level) => skillLevelLabels[level]).join(' / ');

    return levels.length > 1 ? `${names} Mixed` : names;
}

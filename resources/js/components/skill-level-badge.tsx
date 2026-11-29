import { Badge } from '@/components/ui/badge';
import { gameLevelLabel, skillLevelLabels } from '@/lib/skill-level';
import type { SkillLevel } from '@/lib/skill-level';
import { cn } from '@/lib/utils';

export function SkillLevelBadge({ level, className }: { level: SkillLevel; className?: string }) {
    return (
        <Badge variant="outline" className={cn('shrink-0 font-medium', className)}>
            {skillLevelLabels[level]}
        </Badge>
    );
}

/** The level of a whole game; purple when it mixes two. */
export function GameLevelBadge({ levels, className }: { levels: SkillLevel[]; className?: string }) {
    if (levels.length === 0) {
        return null;
    }

    return (
        <Badge
            variant="outline"
            className={cn(
                'shrink-0 font-medium',
                levels.length > 1 &&
                    'border-purple-300 bg-purple-100 text-purple-800 dark:border-purple-800 dark:bg-purple-950 dark:text-purple-200',
                className,
            )}
        >
            {gameLevelLabel(levels)}
        </Badge>
    );
}

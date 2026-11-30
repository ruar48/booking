import { router } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { skillLevelLabels, skillLevels } from '@/lib/skill-level';
import type { SkillLevel } from '@/lib/skill-level';
import { cn } from '@/lib/utils';
import { update as updateLevel } from '@/routes/open-play/players/level';

type Props = {
    sessionId: number;
    player: { playerId: number; name: string; skillLevel: SkillLevel };
    className?: string;
};

/** A player's level that staff can correct; it is saved to their profile. */
export function SkillLevelMenu({ sessionId, player, className }: Props) {
    const [saving, setSaving] = useState(false);

    const change = (level: string) => {
        if (level === player.skillLevel) {
            return;
        }

        setSaving(true);
        router.patch(
            updateLevel([sessionId, player.playerId]).url,
            { skill_level: level },
            { preserveScroll: true, preserveState: true, onFinish: () => setSaving(false) },
        );
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className={cn('h-7 shrink-0 gap-1 px-2 text-xs', className)}
                    disabled={saving}
                    aria-label={`Change level of ${player.name}, now ${skillLevelLabels[player.skillLevel]}`}
                >
                    {skillLevelLabels[player.skillLevel]}
                    <ChevronDown className="size-3" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                <DropdownMenuLabel>Level of {player.name}</DropdownMenuLabel>
                <DropdownMenuRadioGroup value={player.skillLevel} onValueChange={change}>
                    {skillLevels.map((level) => (
                        <DropdownMenuRadioItem key={level} value={level}>
                            {skillLevelLabels[level]}
                        </DropdownMenuRadioItem>
                    ))}
                </DropdownMenuRadioGroup>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

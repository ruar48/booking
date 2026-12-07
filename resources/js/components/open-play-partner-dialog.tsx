import { router } from '@inertiajs/react';
import { Lock } from 'lucide-react';
import { useState } from 'react';

import { SkillLevelBadge } from '@/components/skill-level-badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { skillLevels } from '@/lib/skill-level';
import { lock as lockPartners } from '@/routes/open-play/stack/partner';
import type { OpenPlayStackBoard as Board, StackPlayer } from '@/types/booking';

type Props = { sessionId: number; player: StackPlayer; board: Board; onClose: () => void };

/** Staff choosing who a waiting player is locked in with as a partner. */
export function OpenPlayPartnerDialog({ sessionId, player, board, onClose }: Props) {
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const others = board.waiting.filter((other) => other.id !== player.id && other.partnerId === null);

    const lock = (partner: StackPlayer) => {
        setSaving(true);
        router.put(
            lockPartners([sessionId, player.id]).url,
            { partner_entry_id: partner.id },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: onClose,
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Lock in a partner for {player.name}</DialogTitle>
                    <DialogDescription>
                        They are called together and play on the same team every game, until you unlock them or one
                        sits out. They wait at whichever of their two places is further back.
                    </DialogDescription>
                </DialogHeader>

                {others.length === 0 ? (
                    <p className="text-sm text-muted-foreground">Nobody else in line is free to be a partner.</p>
                ) : (
                    <ul className="max-h-80 divide-y overflow-y-auto rounded-lg border">
                        {others.map((other) => {
                            const { blocked, note } = pairing(player, other, board);

                            return (
                                <li key={other.id} className="flex items-center gap-3 px-3 py-2">
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-medium">{other.name}</p>
                                        {note && <p className="text-xs text-amber-700 dark:text-amber-300">{note}</p>}
                                    </div>
                                    <SkillLevelBadge level={other.skillLevel} />
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={saving || blocked}
                                        aria-label={`Lock in with ${other.name}`}
                                        onClick={() => lock(other)}
                                    >
                                        <Lock className="size-4" />
                                        Lock in
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                )}

                {error && (
                    <p role="alert" className="text-sm text-destructive">
                        {error}
                    </p>
                )}

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
                        Cancel
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** What staff should know before locking these two in. */
function pairing(one: StackPlayer, two: StackPlayer, board: Board): { blocked: boolean; note: string | null } {
    const ranks = [one, two].map((player) => skillLevels.indexOf(player.skillLevel));
    const low = Math.min(...ranks);
    const gap = Math.max(...ranks) - low;

    if (board.matching?.mix_all_levels) {
        return { blocked: false, note: null };
    }

    if (gap > 1) {
        return { blocked: true, note: 'Advanced and Beginner players never share a game.' };
    }

    const mixes = low === 0 ? board.matching?.mix_intermediate_beginner : board.matching?.mix_advanced_intermediate;

    return {
        blocked: false,
        note:
            gap === 1 && !mixes
                ? "Mixing these levels is off, so they won't be called automatically."
                : null,
    };
}

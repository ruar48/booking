import { router } from '@inertiajs/react';
import { CircleCheck, Megaphone, UserCog } from 'lucide-react';
import { useState } from 'react';

import { SkillLevelBadge } from '@/components/skill-level-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    assign as assignCourt,
    call as callNext,
    finish as finishCourt,
    score as updateScore,
} from '@/routes/open-play/courts';
import type { OpenPlayStackBoard as Board, StackCourt } from '@/types/booking';

const visit = { preserveScroll: true, preserveState: true } as const;

type Props = { sessionId: number; court: StackCourt; board: Board };

/**
 * Staff's controls for one court. Key it by the game number: the score boxes
 * belong to one game.
 */
export function OpenPlayCourtControls({ sessionId, court, board }: Props) {
    const [scores, setScores] = useState<[string, string]>([
        court.game?.score?.[0].toString() ?? '',
        court.game?.score?.[1].toString() ?? '',
    ]);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [choosing, setChoosing] = useState(false);

    const playing = court.players.length > 0;
    const matching = board.matching;
    const live = board.status === 'live';
    const canChoose = !!matching?.allow_manual_assignment && (playing ? matching.allow_override : live);
    const payload = { team1_score: scores[0], team2_score: scores[1] };

    const options = {
        ...visit,
        onStart: () => {
            setBusy(true);
            setError(null);
        },
        onError: (errors: Record<string, string>) => setError(Object.values(errors)[0] ?? null),
        onFinish: () => setBusy(false),
    };

    return (
        <div className="mt-4 space-y-2">
            {playing && court.game && (
                <div className="flex items-end gap-2">
                    {([0, 1] as const).map((team) => (
                        <div key={team} className="grid flex-1 gap-1">
                            <Label htmlFor={`score-${court.id}-${team}`} className="text-xs text-muted-foreground">
                                Team {team + 1}
                            </Label>
                            <Input
                                id={`score-${court.id}-${team}`}
                                type="number"
                                inputMode="numeric"
                                min={0}
                                max={99}
                                value={scores[team]}
                                onChange={(event) =>
                                    setScores(
                                        team === 0 ? [event.target.value, scores[1]] : [scores[0], event.target.value],
                                    )
                                }
                            />
                        </div>
                    ))}
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy || scores[0] === '' || scores[1] === ''}
                        onClick={() => router.patch(updateScore([sessionId, court.id]).url, payload, options)}
                    >
                        Show score
                    </Button>
                </div>
            )}

            {error && <p className="text-sm text-destructive">{error}</p>}

            {playing ? (
                <Button
                    type="button"
                    className="w-full"
                    disabled={busy}
                    onClick={() => router.post(finishCourt([sessionId, court.id]).url, payload, options)}
                >
                    <CircleCheck className="size-4" />
                    {busy ? 'Saving…' : 'Game done'}
                </Button>
            ) : (
                live &&
                (!matching?.auto_assign || board.nextUp.length > 0) && (
                    <Button
                        type="button"
                        className="w-full"
                        disabled={busy || board.nextUp.length === 0}
                        onClick={() => router.post(callNext([sessionId, court.id]).url, {}, options)}
                    >
                        <Megaphone className="size-4" />
                        Call next group
                    </Button>
                )
            )}

            {canChoose && (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="w-full"
                    disabled={busy}
                    onClick={() => setChoosing(true)}
                >
                    <UserCog className="size-4" />
                    {playing ? 'Change players' : 'Pick players'}
                </Button>
            )}

            {choosing && (
                <ChoosePlayersDialog
                    sessionId={sessionId}
                    court={court}
                    board={board}
                    onClose={() => setChoosing(false)}
                />
            )}
        </div>
    );
}

function ChoosePlayersDialog({ sessionId, court, board, onClose }: Props & { onClose: () => void }) {
    const playing = court.players.length > 0;
    const [chosen, setChosen] = useState<number[]>(court.players.map((player) => player.id));
    const [override, setOverride] = useState(playing);
    const [saving, setSaving] = useState(false);

    const full = chosen.length === board.playersPerCourt;

    const toggle = (id: number) =>
        setChosen(chosen.includes(id) ? chosen.filter((other) => other !== id) : [...chosen, id]);

    const save = () => {
        setSaving(true);
        router.post(
            assignCourt([sessionId, court.id]).url,
            { entry_ids: chosen, override },
            { ...visit, onSuccess: onClose, onFinish: () => setSaving(false) },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {playing ? 'Change players on' : 'Pick players for'} {court.name}
                    </DialogTitle>
                    <DialogDescription>
                        {playing
                            ? 'The current game is called off and starts over with the new group. Anyone you take off gets their place in line back.'
                            : `Pick ${board.playersPerCourt} players. Teams are balanced for you.`}
                    </DialogDescription>
                </DialogHeader>

                <ul className="max-h-80 divide-y overflow-y-auto rounded-lg border">
                    {[...court.players, ...board.waiting].map((player) => {
                        const picked = chosen.includes(player.id);

                        return (
                            <li key={player.id}>
                                <Label className="flex cursor-pointer items-center gap-3 px-3 py-2.5 font-normal">
                                    <Checkbox
                                        checked={picked}
                                        disabled={!picked && full}
                                        onCheckedChange={() => toggle(player.id)}
                                    />
                                    <span className="min-w-0 flex-1 truncate">
                                        {player.name}
                                        {player.resting && <span className="text-muted-foreground"> · resting</span>}
                                    </span>
                                    <SkillLevelBadge level={player.skillLevel} />
                                </Label>
                            </li>
                        );
                    })}
                </ul>

                {!playing && board.matching?.allow_override && (
                    <Label className="flex items-center gap-2 font-normal">
                        <Checkbox checked={override} onCheckedChange={(checked) => setOverride(checked === true)} />
                        Override the mixing and rest rules
                    </Label>
                )}

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose} disabled={saving}>
                        Cancel
                    </Button>
                    <Button type="button" onClick={save} disabled={saving || !full}>
                        Put on court ({chosen.length}/{board.playersPerCourt})
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

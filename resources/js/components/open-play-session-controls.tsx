import { router } from '@inertiajs/react';
import { Check, Copy, Flag, MonitorPlay, Play, Square } from 'lucide-react';
import { useState } from 'react';

import { ConfirmDialog } from '@/components/confirm-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { cn } from '@/lib/utils';
import { display } from '@/routes/open-play';
import { end as endBoard, lastGames, start as startBoard } from '@/routes/open-play/board';
import type { OpenPlayBoardStatus, OpenPlayStackBoard as Board } from '@/types/booking';

const statuses: Record<OpenPlayBoardStatus, { label: string; hint: string; tone: string }> = {
    not_started: {
        label: 'Not started',
        hint: 'Players can stack, but nobody is called and the live display is not shared yet.',
        tone: 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-100',
    },
    live: {
        label: 'Live',
        hint: 'Groups are being called and the board is shared on the live display.',
        tone: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100',
    },
    last_games: {
        label: 'Last games',
        hint: 'Games on court can finish. No more groups are called.',
        tone: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-100',
    },
    ended: {
        label: 'Ended',
        hint: 'The live display shows the results.',
        tone: 'bg-slate-200 text-slate-800 dark:bg-slate-700 dark:text-slate-100',
    },
};

/** Starting, winding down and ending a paddle-stacking session. */
export function OpenPlaySessionControls({ sessionId, board }: { sessionId: number; board: Board }) {
    const [busy, setBusy] = useState(false);
    const [ending, setEnding] = useState(false);
    const [callOff, setCallOff] = useState(false);
    const [unconfirmed, setUnconfirmed] = useState(false);
    const [copied, setCopied] = useState(false);

    const { status } = board;
    const onCourt = board.courts.filter((court) => court.players.length > 0).length;

    const send = (url: string, data: Record<string, boolean> = {}, onSuccess?: () => void) =>
        router.post(url, data, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(true),
            onSuccess,
            onFinish: () => setBusy(false),
        });

    const copyLink = () => {
        navigator.clipboard.writeText(`${window.location.origin}${display().url}`).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <Card>
            <CardContent className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                <div className="space-y-1">
                    <p className="flex items-center gap-2 font-semibold">
                        Session
                        <Badge variant="secondary" className={cn(statuses[status].tone)}>
                            {statuses[status].label}
                        </Badge>
                    </p>
                    <p className="text-sm text-muted-foreground">{statuses[status].hint}</p>
                </div>

                <div className="flex flex-wrap gap-2">
                    {status !== 'not_started' && (
                        <>
                            <Button type="button" variant="outline" asChild>
                                <a href={display().url} target="_blank" rel="noreferrer">
                                    <MonitorPlay className="size-4" />
                                    Open display
                                </a>
                            </Button>
                            <Button type="button" variant="outline" onClick={copyLink}>
                                {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
                                {copied ? 'Copied' : 'Copy link'}
                            </Button>
                        </>
                    )}
                    {status !== 'live' && (
                        <Button
                            type="button"
                            variant={status === 'not_started' ? 'default' : 'outline'}
                            disabled={busy}
                            onClick={() => send(startBoard(sessionId).url)}
                        >
                            <Play className="size-4" />
                            {status === 'not_started'
                                ? 'Start session'
                                : status === 'last_games'
                                  ? 'Keep playing'
                                  : 'Reopen session'}
                        </Button>
                    )}
                    {status === 'live' && (
                        <Button
                            type="button"
                            variant="outline"
                            disabled={busy}
                            onClick={() => send(lastGames(sessionId).url)}
                        >
                            <Flag className="size-4" />
                            Last games
                        </Button>
                    )}
                    {(status === 'live' || status === 'last_games') && (
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={busy}
                            onClick={() => {
                                setCallOff(false);
                                setUnconfirmed(false);
                                setEnding(true);
                            }}
                        >
                            <Square className="size-4" />
                            End session
                        </Button>
                    )}
                </div>
            </CardContent>

            <ConfirmDialog
                open={ending}
                onOpenChange={setEnding}
                title="End session"
                description="The queue is cleared and the live display shows the final results. Recorded games are kept."
                confirmLabel="End session"
                variant="destructive"
                loading={busy}
                onConfirm={() => {
                    if (onCourt > 0 && !callOff) {
                        setUnconfirmed(true);

                        return;
                    }

                    send(endBoard(sessionId).url, { call_off: callOff }, () => setEnding(false));
                }}
            >
                {unconfirmed && onCourt > 0 && !callOff && (
                    <p className="text-sm text-destructive">Tick the box to call the games off, or finish them first.</p>
                )}
                {onCourt > 0 && (
                    <Label className="flex items-start gap-2 font-normal">
                        <Checkbox checked={callOff} onCheckedChange={(checked) => setCallOff(checked === true)} />
                        <span>
                            {onCourt === 1 ? 'A game is' : `${onCourt} games are`} still on court. Call{' '}
                            {onCourt === 1 ? 'it' : 'them'} off without a result. To keep a result, cancel and press Game
                            done first.
                        </span>
                    </Label>
                )}
            </ConfirmDialog>
        </Card>
    );
}

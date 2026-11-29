import { router } from '@inertiajs/react';
import { History, Pencil } from 'lucide-react';
import { useState } from 'react';

import { GameLevelBadge } from '@/components/skill-level-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { formatTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { result as saveResult } from '@/routes/open-play/stack-games';
import type { PaddleGame } from '@/types/booking';

/** Staff's list of finished games, for entering or correcting results. */
export function OpenPlayGameLog({ sessionId, games }: { sessionId: number; games: PaddleGame[] }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <History className="size-5" />
                    Finished games
                </CardTitle>
                <CardDescription>
                    The leaderboard follows these results. Games without a score don&apos;t count.
                </CardDescription>
            </CardHeader>
            <CardContent>
                {games.length === 0 ? (
                    <p className="text-sm text-muted-foreground">No games finished yet.</p>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {games.map((game) => (
                            <GameRow key={game.id} sessionId={sessionId} game={game} />
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function GameRow({ sessionId, game }: { sessionId: number; game: PaddleGame }) {
    const [editing, setEditing] = useState(false);
    const [scores, setScores] = useState<[string, string]>(['', '']);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const startEditing = () => {
        setScores([game.score?.[0].toString() ?? '', game.score?.[1].toString() ?? '']);
        setError(null);
        setEditing(true);
    };

    const save = () => {
        setSaving(true);
        router.patch(
            saveResult([sessionId, game.id]).url,
            { team1_score: scores[0], team2_score: scores[1] },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setEditing(false),
                onError: (errors) => setError(Object.values(errors)[0] as string),
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-2.5 text-sm">
            <div className="w-28 shrink-0 text-xs text-muted-foreground">
                <p className="font-semibold text-foreground">Game {game.number}</p>
                <p>
                    {game.court ?? '—'} · {formatTime(game.completedAt)}
                </p>
            </div>
            <div className="min-w-48 flex-1">
                {game.teams.map((team, index) => (
                    <p key={index} className={cn('truncate', game.winner === index + 1 && 'font-semibold')}>
                        {team.map((player) => player.name).join(' & ') || '—'}
                        {game.winner === index + 1 && ' 🏆'}
                    </p>
                ))}
            </div>
            <GameLevelBadge levels={game.levels} />
            {editing ? (
                <div className="flex items-center gap-2">
                    {([0, 1] as const).map((team) => (
                        <Input
                            key={team}
                            type="number"
                            min={0}
                            max={99}
                            aria-label={`Team ${team + 1} score`}
                            className="w-16"
                            value={scores[team]}
                            onChange={(event) =>
                                setScores(team === 0 ? [event.target.value, scores[1]] : [scores[0], event.target.value])
                            }
                        />
                    ))}
                    <Button
                        type="button"
                        size="sm"
                        disabled={saving || scores[0] === '' || scores[1] === ''}
                        onClick={save}
                    >
                        Save
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>
                        Cancel
                    </Button>
                </div>
            ) : (
                <div className="flex items-center gap-2">
                    <span className="font-semibold tabular-nums">
                        {game.score ? `${game.score[0]}–${game.score[1]}` : 'No score'}
                    </span>
                    <Button type="button" size="sm" variant="ghost" onClick={startEditing}>
                        <Pencil className="size-4" />
                        {game.score ? 'Correct' : 'Enter result'}
                    </Button>
                </div>
            )}
            {editing && error && <p className="w-full text-destructive">{error}</p>}
        </li>
    );
}

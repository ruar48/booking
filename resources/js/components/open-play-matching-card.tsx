import { useForm } from '@inertiajs/react';
import { SlidersHorizontal } from 'lucide-react';
import type { FormEvent } from 'react';

import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { update as updateMatching } from '@/routes/open-play/matching';
import type { MatchingSettings } from '@/types/booking';

const switches: { key: Exclude<keyof MatchingSettings, 'max_team_gap' | 'max_wait_minutes'>; label: string; hint: string }[] = [
    {
        key: 'mix_up_players',
        label: 'Mix up players',
        hint: "First games follow check-in order. After that, each game is drawn from the first 6 in line (3 for singles). Whoever isn't picked plays in the next game. The draw avoids putting people together who just played each other, and teams are drawn too. Off: the next players in line.",
    },
    {
        key: 'mix_all_levels',
        label: 'Mix all levels',
        hint: 'Anyone may play with anyone, Advanced with Beginners too. Teams are still split as evenly as they can be. Overrides the mixing rules below and the team gap.',
    },
    {
        key: 'winners_play_winners',
        label: 'Winners play winners',
        hint: 'A team that wins waits together and faces the next team to win, before the line. Winners of that game go back to the line. Needs a final score.',
    },
    {
        key: 'mix_advanced_intermediate',
        label: 'Mix Advanced + Intermediate',
        hint: 'Advanced players may join Intermediate games.',
    },
    {
        key: 'mix_intermediate_beginner',
        label: 'Mix Intermediate + Beginner',
        hint: 'Intermediate players may join Beginner games.',
    },
    {
        key: 'prioritize_same_level',
        label: 'Same level first',
        hint: "Mix only when the next player's own level can't fill the court. Off: the next players in line who may play together.",
    },
    {
        key: 'fewest_games_first',
        label: 'Fewest games first',
        hint: 'Whoever has played least goes first, then whoever waited longest. Off: arrival order.',
    },
    {
        key: 'average_latecomers',
        label: 'Latecomers start at the average',
        hint: 'Counts walk-ins and late players as having played their level’s average. Off: 0 games always goes before 1 game.',
    },
    {
        key: 'allow_back_to_back',
        label: 'Allow back-to-back games',
        hint: 'Off: players sit out a game after playing. Turn on when too few players are here to fill the courts.',
    },
    {
        key: 'auto_assign',
        label: 'Call groups automatically',
        hint: 'Off: free courts show who is next up, and you call them.',
    },
    {
        key: 'allow_manual_assignment',
        label: 'Manual court assignment',
        hint: 'Staff may pick who plays on a free court.',
    },
    {
        key: 'allow_override',
        label: 'Allow overrides',
        hint: 'Staff may break the mixing rules or swap players already called. Advanced and Beginner still never mix.',
    },
];

/** The skill matching rules, shared by every paddle-stacking session. */
export function OpenPlayMatchingCard({ sessionId, settings }: { sessionId: number; settings: MatchingSettings }) {
    const { data, setData, put, processing, isDirty, setDefaults } = useForm<MatchingSettings>(settings);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        put(updateMatching(sessionId).url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setDefaults(),
        });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <SlidersHorizontal className="size-5" />
                    Skill matching
                </CardTitle>
                <CardDescription>Who may play together. Applies to every paddle-stacking session.</CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="space-y-4">
                    {switches.map(({ key, label, hint }) => (
                        <div key={key} className="flex items-start justify-between gap-4">
                            <div>
                                <Label htmlFor={`matching-${key}`}>{label}</Label>
                                <p className="text-xs text-muted-foreground">{hint}</p>
                            </div>
                            <Switch
                                id={`matching-${key}`}
                                checked={data[key]}
                                onCheckedChange={(checked) => setData(key, checked)}
                            />
                        </div>
                    ))}
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <Label htmlFor="matching-wait">Longest wait</Label>
                            <p className="text-xs text-muted-foreground">
                                Whoever has waited this long plays in the next game they can, ahead of everyone —
                                winners waiting too.
                            </p>
                        </div>
                        <Select
                            value={String(data.max_wait_minutes)}
                            onValueChange={(value) => setData('max_wait_minutes', Number(value))}
                        >
                            <SelectTrigger id="matching-wait" className="w-40 shrink-0">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {[10, 15, 20, 30, 45].map((minutes) => (
                                    <SelectItem key={minutes} value={String(minutes)}>
                                        {minutes} minutes
                                    </SelectItem>
                                ))}
                                <SelectItem value="0">No limit</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="flex items-start justify-between gap-4">
                        <div>
                            <Label htmlFor="matching-gap">Maximum skill gap between teams</Label>
                            <p className="text-xs text-muted-foreground">
                                One level allows 1 Advanced + 3 Intermediate; even teams needs 2 + 2.
                            </p>
                        </div>
                        <Select
                            value={String(data.max_team_gap)}
                            onValueChange={(value) => setData('max_team_gap', Number(value))}
                        >
                            <SelectTrigger id="matching-gap" className="w-40 shrink-0">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="0">Even teams only</SelectItem>
                                <SelectItem value="1">One level</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <Button type="submit" disabled={processing || !isDirty}>
                        Save matching rules
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

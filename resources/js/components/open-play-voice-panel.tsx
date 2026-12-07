import { router, useForm } from '@inertiajs/react';
import { Play, Volume2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import type { FormEvent } from 'react';

import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useOpenPlayAnnouncements } from '@/hooks/use-open-play-announcements';
import { announcer } from '@/lib/announcer';
import { announceStateFromStack } from '@/lib/open-play-announcements';
import { update as updateAnnouncements } from '@/routes/open-play/announcements';
import type { AnnouncementSettings, OpenPlayStackBoard } from '@/types/booking';

/** Per device: with several staff devices open, only one need speak. */
const SPEAK_HERE_KEY = 'open-play.voice.speak-here';

function readSpeakHere(): boolean {
    try {
        return window.localStorage.getItem(SPEAK_HERE_KEY) !== 'off';
    } catch {
        return true;
    }
}

/** Everything but the on/off switch, which takes effect at once. */
type VoiceForm = Omit<AnnouncementSettings, 'enabled'>;

const SAMPLE =
    'Court 1 is done. Winners: Sarah and Mike, 11 to 7, over David and Rosa. Next in line, please get ready: Ella and Leo.';

const sliders: {
    key: 'delay' | 'pause' | 'rate' | 'volume';
    label: string;
    min: number;
    max: number;
    step: number;
    show: (value: number) => string;
}[] = [
    { key: 'delay', label: 'Delay before speaking', min: 0, max: 30, step: 1, show: (value) => `${value}s` },
    { key: 'pause', label: 'Pause between sentences', min: 0, max: 3, step: 0.1, show: (value) => `${value.toFixed(1)}s` },
    { key: 'rate', label: 'Speed', min: 0.6, max: 1.4, step: 0.05, show: (value) => `${Math.round(value * 100)}%` },
    { key: 'volume', label: 'Volume', min: 10, max: 100, step: 10, show: (value) => `${value}%` },
];

const switches: { key: 'full_names' | 'say_result' | 'say_court_call' | 'say_next'; label: string }[] = [
    { key: 'say_result', label: 'Game done: say who won (no score)' },
    { key: 'say_court_call', label: 'Game done: call players to the court' },
    { key: 'say_next', label: 'Game done: who gets ready next' },
    { key: 'full_names', label: 'Always add the last initial' },
];

/**
 * Staff's controls for the voice. Only staff devices speak (the TV display
 * stays silent), each call the moment staff's tap comes back.
 */
export function OpenPlayVoicePanel({
    sessionId,
    board,
    settings,
}: {
    sessionId: number;
    board: OpenPlayStackBoard;
    settings: AnnouncementSettings;
}) {
    const { enabled, ...voice } = settings;
    const { data, setData, put, processing, isDirty, setDefaults } = useForm<VoiceForm>(voice);
    const [switching, setSwitching] = useState(false);
    const [speakHere, setSpeakHere] = useState(readSpeakHere);
    const url = updateAnnouncements(sessionId).url;

    const live = useMemo(() => announceStateFromStack(sessionId, board, settings), [sessionId, board, settings]);

    useOpenPlayAnnouncements(live, speakHere);

    const chooseSpeakHere = (checked: boolean) => {
        setSpeakHere(checked);

        try {
            window.localStorage.setItem(SPEAK_HERE_KEY, checked ? 'on' : 'off');
        } catch {
            // Private mode: it lasts until the page is left, that's all.
        }
    };

    // The test voice stays off outside the test.
    useEffect(() => () => announcer.stop(), []);

    const toggle = (checked: boolean) =>
        router.put(
            url,
            { enabled: checked },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setSwitching(true),
                onFinish: () => setSwitching(false),
            },
        );

    const submit = (event: FormEvent) => {
        event.preventDefault();
        put(url, { preserveScroll: true, preserveState: true, onSuccess: () => setDefaults() });
    };

    const test = () => {
        // Cuts off a test still speaking, so the latest settings are heard.
        announcer.stop();
        announcer.configure(data);
        announcer.start();
        announcer.say(SAMPLE);
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4 rounded-xl border p-4">
            <div className="flex items-center justify-between gap-3">
                <div>
                    <h3 className="flex items-center gap-2 font-semibold">
                        <Volume2 className="size-4" />
                        Voice
                    </h3>
                    <p className="text-xs text-muted-foreground">{enabled ? 'On for staff devices · the TV stays silent' : 'Off for staff devices'}</p>
                </div>
                <Switch
                    aria-label="Voice announcements"
                    checked={enabled}
                    disabled={switching}
                    onCheckedChange={toggle}
                />
            </div>

            <div className="flex items-center justify-between gap-3">
                <div>
                    <Label htmlFor="voice-speak-here" className="font-normal">
                        Speak on this device
                    </Label>
                    <p className="text-xs text-muted-foreground">
                        Instantly, as you tap. Turn off on other staff devices so only one speaks.
                    </p>
                </div>
                <Switch
                    id="voice-speak-here"
                    checked={speakHere}
                    disabled={!enabled}
                    onCheckedChange={chooseSpeakHere}
                />
            </div>

            <div className="grid gap-3">
                {sliders.map(({ key, label, min, max, step, show }) => (
                    <div key={key} className="grid gap-1">
                        <div className="flex justify-between text-sm">
                            <Label htmlFor={`voice-${key}`} className="font-normal">
                                {label}
                            </Label>
                            <span className="text-muted-foreground tabular-nums">{show(data[key])}</span>
                        </div>
                        <input
                            id={`voice-${key}`}
                            type="range"
                            min={min}
                            max={max}
                            step={step}
                            value={data[key]}
                            onChange={(event) => setData(key, Number(event.target.value))}
                            className="w-full accent-primary"
                        />
                    </div>
                ))}
                <div className="flex items-center justify-between gap-3">
                    <Label htmlFor="voice-repeat" className="font-normal">
                        Say each one
                    </Label>
                    <Select value={String(data.repeat)} onValueChange={(value) => setData('repeat', Number(value))}>
                        <SelectTrigger id="voice-repeat" className="w-28">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="1">Once</SelectItem>
                            <SelectItem value="2">Twice</SelectItem>
                            <SelectItem value="3">3 times</SelectItem>
                        </SelectContent>
                    </Select>
                </div>
            </div>

            <div className="grid gap-2.5 border-t pt-3">
                {switches.map(({ key, label }) => (
                    <div key={key} className="flex items-center justify-between gap-3">
                        <Label htmlFor={`voice-${key}`} className="font-normal">
                            {label}
                        </Label>
                        <Switch
                            id={`voice-${key}`}
                            checked={data[key]}
                            onCheckedChange={(checked) => setData(key, checked)}
                        />
                    </div>
                ))}
            </div>

            <div className="mt-auto grid grid-cols-2 gap-2">
                <Button type="button" variant="outline" onClick={test}>
                    <Play className="size-4" />
                    Test here
                </Button>
                <Button type="submit" disabled={processing || !isDirty}>
                    Save
                </Button>
            </div>
        </form>
    );
}

import { Megaphone, Volume2, VolumeX } from 'lucide-react';
import { useSyncExternalStore } from 'react';

import { announcer } from '@/lib/announcer';
import { nextInLine } from '@/lib/open-play-announcements';
import { cn } from '@/lib/utils';
import { isProfessionalVoice, voiceLabel } from '@/lib/voice-quality';
import type { OpenPlayDisplay } from '@/types/booking';

function useAnnouncer() {
    return useSyncExternalStore(announcer.subscribe, announcer.getState, announcer.getServerState);
}

/** Turns announcements on for this device only. */
export function SoundButton() {
    const { on } = useAnnouncer();

    return (
        <button
            type="button"
            aria-pressed={on}
            onClick={() => (on ? announcer.stop() : announcer.start())}
            className={cn(
                'flex items-center gap-1.5 rounded-full px-3 py-2 text-sm font-semibold 2xl:px-5 2xl:text-xl',
                on ? 'bg-brand-lime text-brand-navy' : 'bg-white/10 hover:bg-white/20',
            )}
        >
            {on ? <Volume2 className="size-4 2xl:size-6" /> : <VolumeX className="size-4 2xl:size-6" />}
            {on ? 'Sound on' : 'Turn on sound'}
        </button>
    );
}

/** Voice, speed and volume, shown while sound is on. */
export function SoundSettings({ display }: { display: OpenPlayDisplay }) {
    const { on, voices, settings, last } = useAnnouncer();

    if (!on) {
        return null;
    }

    const professional = voices.filter(isProfessionalVoice);
    const standard = voices.filter((voice) => !isProfessionalVoice(voice));
    const field = 'flex items-center gap-2 text-sm text-slate-300';

    return (
        <div className="flex flex-wrap items-center gap-x-5 gap-y-3 rounded-2xl bg-white/5 px-4 py-3">
            {!announcer.canSpeak() && (
                <p className="w-full text-sm text-amber-300">
                    This device has no voice. It will chime and show the announcement instead.
                </p>
            )}
            {voices.length > 0 && (
                <label className={field}>
                    Voice
                    <select
                        value={settings.voiceURI ?? ''}
                        onChange={(event) => announcer.configure({ voiceURI: event.target.value || null })}
                        className="max-w-64 rounded-lg bg-brand-navy px-2 py-1.5 text-white"
                    >
                        <option value="">Best available ({voiceLabel(voices[0])})</option>
                        {[
                            { label: 'Professional', options: professional },
                            { label: 'Standard', options: standard },
                        ]
                            .filter((group) => group.options.length > 0)
                            .map((group) => (
                                <optgroup key={group.label} label={group.label}>
                                    {group.options.map((voice) => (
                                        <option key={voice.voiceURI} value={voice.voiceURI}>
                                            {voiceLabel(voice)}
                                        </option>
                                    ))}
                                </optgroup>
                            ))}
                    </select>
                </label>
            )}
            {voices.length > 0 && professional.length === 0 && (
                <p className="order-last w-full text-sm text-slate-400">
                    This device only has standard voices. Microsoft Edge on a computer has the most professional ones.
                </p>
            )}
            <label className={field}>
                Speed
                <input
                    type="range"
                    min={0.6}
                    max={1.4}
                    step={0.05}
                    value={settings.rate}
                    onChange={(event) => announcer.configure({ rate: Number(event.target.value) })}
                    className="w-24 accent-brand-lime"
                />
            </label>
            <label className={field}>
                Volume
                <input
                    type="range"
                    min={0.1}
                    max={1}
                    step={0.1}
                    value={settings.volume}
                    onChange={(event) => announcer.configure({ volume: Number(event.target.value) })}
                    className="w-24 accent-brand-lime"
                />
            </label>
            <div className="flex gap-2">
                <button
                    type="button"
                    onClick={() =>
                        announcer.say(nextInLine(display) ?? 'This is how announcements will sound on this device.')
                    }
                    className="rounded-full bg-white/10 px-3 py-1.5 text-sm font-semibold hover:bg-white/20"
                >
                    Test
                </button>
                <button
                    type="button"
                    disabled={last === null}
                    onClick={() => announcer.repeat()}
                    className="rounded-full bg-white/10 px-3 py-1.5 text-sm font-semibold hover:bg-white/20 disabled:opacity-40"
                >
                    Repeat last
                </button>
            </div>
        </div>
    );
}

/** The announcement in writing, for noisy courts and devices with no voice. */
export function AnnouncementCaption() {
    const { current } = useAnnouncer();

    return (
        <div aria-live="polite" className="pointer-events-none fixed inset-x-0 bottom-0 z-40 p-3 sm:p-5">
            {current && (
                <p className="mx-auto flex max-w-5xl items-start gap-3 rounded-2xl bg-brand-lime px-5 py-4 text-base font-bold text-brand-navy shadow-2xl sm:text-xl 2xl:text-3xl">
                    <Megaphone className="mt-0.5 size-6 shrink-0 2xl:size-9" />
                    {current}
                </p>
            )}
        </div>
    );
}

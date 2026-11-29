/**
 * Speaks announcements one at a time with the browser's own voice, after a
 * chime. One per page: there is one speaker to share.
 *
 * Browsers allow no sound until the page is tapped, so it always starts off
 * and start() must be called from a click.
 */

export type AnnouncerSettings = {
    /** Null for the device's best English voice. */
    voiceURI: string | null;
    rate: number;
    volume: number;
};

export type AnnouncerState = {
    on: boolean;
    /** Being announced now; shown as a caption. */
    current: string | null;
    last: string | null;
    voices: SpeechSynthesisVoice[];
    settings: AnnouncerSettings;
};

const STORAGE_KEY = 'open-play-announcer';
const DEFAULTS: AnnouncerSettings = { voiceURI: null, rate: 0.95, volume: 1 };

/** Never let more than this pile up: old news isn't worth hearing. */
const MAX_WAITING = 4;

/** A device with no voice still shows the caption this long. */
const MIN_CAPTION_MS = 5000;

let state: AnnouncerState = { on: false, current: null, last: null, voices: [], settings: DEFAULTS };
const serverState = state;
const listeners = new Set<() => void>();

let waiting: string[] = [];
let running = false;
/** Bumped by stop(), so an announcement cut short doesn't carry on. */
let generation = 0;
let audio: AudioContext | null = null;
let wakeLock: WakeLockSentinel | null = null;
/** Chrome can drop an utterance nothing refers to, and its events with it. */
let utterance: SpeechSynthesisUtterance | null = null;

function update(changes: Partial<AnnouncerState>): void {
    state = { ...state, ...changes };
    listeners.forEach((listener) => listener());
}

function synth(): SpeechSynthesis | null {
    return typeof window !== 'undefined' && 'speechSynthesis' in window ? window.speechSynthesis : null;
}

function loadVoices(): void {
    update({ voices: (synth()?.getVoices() ?? []).filter((voice) => /^en\b/i.test(voice.lang)) });
}

function keepAwake(): void {
    if (state.on && document.visibilityState === 'visible') {
        navigator.wakeLock
            ?.request('screen')
            .then((lock) => {
                // Turned off again while the browser was deciding.
                if (state.on) {
                    wakeLock = lock;
                } else {
                    void lock.release();
                }
            })
            // Not supported or low battery: the screen may sleep, that's all.
            .catch(() => {});
    }
}

export const announcer = {
    subscribe(listener: () => void): () => void {
        listeners.add(listener);

        return () => {
            listeners.delete(listener);
        };
    },

    getState: () => state,

    getServerState: () => serverState,

    /** Whether this device can speak; without it there is the chime and caption. */
    canSpeak: () => synth() !== null,

    /** Call from a click. */
    start(): void {
        if (state.on) {
            return;
        }

        try {
            audio ??= new AudioContext();
            void audio.resume();
        } catch {
            audio = null;
        }

        update({ on: true, settings: readSettings() });
        loadVoices();
        synth()?.addEventListener?.('voiceschanged', loadVoices);
        document.addEventListener('visibilitychange', keepAwake);
        keepAwake();
        announcer.say('Announcements are on.');
    },

    stop(): void {
        generation++;
        waiting = [];
        running = false;
        synth()?.cancel();
        synth()?.removeEventListener?.('voiceschanged', loadVoices);
        document.removeEventListener('visibilitychange', keepAwake);
        void wakeLock?.release().catch(() => {});
        wakeLock = null;
        update({ on: false, current: null });
    },

    say(text: string): void {
        if (!state.on) {
            return;
        }

        waiting = [...waiting, text].slice(-MAX_WAITING);
        void run();
    },

    repeat(): void {
        if (state.last) {
            announcer.say(state.last);
        }
    },

    configure(changes: Partial<AnnouncerSettings>): void {
        const settings = { ...state.settings, ...changes };

        update({ settings });

        try {
            window.localStorage.setItem(STORAGE_KEY, JSON.stringify(settings));
        } catch {
            // Private browsing: the choice lasts until the page closes.
        }
    },
};

function readSettings(): AnnouncerSettings {
    try {
        return { ...DEFAULTS, ...JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? '{}') };
    } catch {
        return DEFAULTS;
    }
}

async function run(): Promise<void> {
    if (running) {
        return;
    }

    running = true;
    const mine = generation;

    while (waiting.length > 0) {
        const text = waiting[0];
        waiting = waiting.slice(1);
        const startedAt = Date.now();

        update({ current: text, last: text });
        await chime();

        // A sentence at a time: some browsers cut long speech short.
        for (const sentence of text.match(/[^.!?]+[.!?]*/g) ?? [text]) {
            if (mine !== generation) {
                return;
            }

            await speak(sentence.trim());
        }

        await pause(Math.max(0, MIN_CAPTION_MS - (Date.now() - startedAt)));

        if (mine !== generation) {
            return;
        }
    }

    running = false;
    update({ current: null });
}

function speak(sentence: string): Promise<void> {
    const speech = synth();

    if (!speech || sentence === '') {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        utterance = new SpeechSynthesisUtterance(sentence);
        utterance.voice = chosenVoice();
        utterance.lang = utterance.voice?.lang ?? 'en-US';
        utterance.rate = state.settings.rate;
        utterance.volume = state.settings.volume;

        // Some devices never report the end. Don't let one hold up the rest.
        let timer = window.setTimeout(finish, 4000);

        function finish(): void {
            window.clearTimeout(timer);
            resolve();
        }

        utterance.onstart = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(finish, 5000 + sentence.length * 150);
        };
        utterance.onend = finish;
        utterance.onerror = finish;

        // Left paused by some browsers after the page was in the background.
        speech.resume();
        speech.speak(utterance);
    });
}

function chosenVoice(): SpeechSynthesisVoice | null {
    const { voices, settings } = state;
    const byLanguage = (pattern: RegExp) => voices.find((voice) => pattern.test(voice.lang));

    return (
        voices.find((voice) => voice.voiceURI === settings.voiceURI) ??
        byLanguage(/^en[-_]PH/i) ??
        byLanguage(/^en[-_]US/i) ??
        voices[0] ??
        null
    );
}

/** Two rising notes, made here so there is no sound file to load. */
async function chime(): Promise<void> {
    if (!audio) {
        return;
    }

    const context = audio;

    try {
        // Phones suspend it when a call or another app takes the speaker.
        await Promise.race([context.resume(), pause(500)]);

        [660, 880].forEach((frequency, index) => {
            const start = context.currentTime + index * 0.22;
            const tone = context.createOscillator();
            const gain = context.createGain();

            tone.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(Math.max(0.0002, 0.4 * state.settings.volume), start + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.5);
            tone.connect(gain).connect(context.destination);
            tone.start(start);
            tone.stop(start + 0.5);
        });
    } catch {
        return;
    }

    await pause(800);
}

function pause(milliseconds: number): Promise<void> {
    return new Promise((resolve) => window.setTimeout(resolve, milliseconds));
}

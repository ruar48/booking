import { bestVoicesFirst } from '@/lib/voice-quality';

/**
 * Speaks announcements one at a time with the best voice the browser has,
 * after a chime. One per page: there is one speaker to share.
 *
 * Browsers allow no sound until the page has been tapped once. Until then it
 * shows each announcement as a caption, and the first tap anywhere (or key)
 * lets it speak. Browsers set to allow autoplay need no tap.
 */

export type AnnouncerState = {
    on: boolean;
    /** Whether the browser lets this page make sound yet. */
    unlocked: boolean;
    /** Being announced now; shown as a caption. */
    current: string | null;
};

/** How to speak; staff set it for every device. */
export type AnnouncerOptions = {
    /** Seconds before speaking. */
    delay: number;
    /** Seconds between sentences. */
    pause: number;
    rate: number;
    /** Percent. */
    volume: number;
    /** How many times to say each announcement. */
    repeat: number;
};

const CHIME_VOLUME = 0.4;

/** Never let more than this pile up: old news isn't worth hearing. */
const MAX_WAITING = 4;

/** A device with no voice still shows the caption this long. */
const MIN_CAPTION_MS = 5000;

const GESTURES = ['click', 'touchend', 'keydown'] as const;

let state: AnnouncerState = { on: false, unlocked: false, current: null };
const serverState = state;
const listeners = new Set<() => void>();

let options: AnnouncerOptions = { delay: 0, pause: 0.3, rate: 0.95, volume: 100, repeat: 1 };
let voices: SpeechSynthesisVoice[] = [];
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
    voices = bestVoicesFirst(
        (synth()?.getVoices() ?? []).filter((voice) => /^en([-_]|$)/i.test(voice.lang)),
    );
}

function markUnlocked(): void {
    GESTURES.forEach((gesture) => document.removeEventListener(gesture, unlock, true));

    if (!state.unlocked) {
        update({ unlocked: true });
    }
}

/** Runs inside the visitor's first tap or key press. */
function unlock(): void {
    void audio?.resume().catch(() => {});

    const speech = synth();

    // Phones only allow later speech once some has been started by a tap.
    if (speech && !speech.speaking) {
        const silence = new SpeechSynthesisUtterance(' ');
        silence.volume = 0;
        speech.speak(silence);
    }

    markUnlocked();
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

    /** Takes effect from the next sentence. */
    configure(next: AnnouncerOptions): void {
        options = next;
    },

    start(): void {
        if (state.on) {
            return;
        }

        update({ on: true });
        loadVoices();
        synth()?.addEventListener?.('voiceschanged', loadVoices);
        document.addEventListener('visibilitychange', keepAwake);
        keepAwake();

        try {
            audio ??= new AudioContext();
        } catch {
            audio = null;
        }

        if (state.unlocked) {
            return;
        }

        GESTURES.forEach((gesture) => document.addEventListener(gesture, unlock, true));

        // Allowed from the start when the browser is set to autoplay.
        if (audio?.state === 'running' || navigator.userActivation?.hasBeenActive) {
            void audio?.resume().catch(() => {});
            markUnlocked();
        }
    },

    stop(): void {
        generation++;
        waiting = [];
        running = false;
        synth()?.cancel();
        synth()?.removeEventListener?.('voiceschanged', loadVoices);
        document.removeEventListener('visibilitychange', keepAwake);
        GESTURES.forEach((gesture) => document.removeEventListener(gesture, unlock, true));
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
};

async function run(): Promise<void> {
    if (running) {
        return;
    }

    running = true;
    const mine = generation;

    while (waiting.length > 0) {
        const text = waiting[0];
        waiting = waiting.slice(1);

        await pause(options.delay * 1000);

        if (mine !== generation) {
            return;
        }

        const startedAt = Date.now();

        update({ current: text });

        if (state.unlocked) {
            // The chime wakes the audio a phone suspended; the hum needs it awake.
            await chime();

            const releaseSpeaker = holdSpeaker();

            try {
                // A sentence at a time: some browsers cut long speech short.
                const sentences = text.match(/[^.!?]+[.!?]*/g) ?? [text];
                const times = Math.max(1, options.repeat);

                for (let spoken = 0; spoken < sentences.length * times; spoken++) {
                    if (spoken > 0) {
                        await pause(options.pause * 1000);
                    }

                    if (mine !== generation) {
                        return;
                    }

                    await speak(sentences[spoken % sentences.length].trim());
                }
            } finally {
                releaseSpeaker();
            }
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
        utterance.voice = voices[0] ?? null;
        utterance.lang = utterance.voice?.lang ?? 'en-US';
        utterance.rate = options.rate;
        utterance.volume = options.volume / 100;

        // Some devices never report the end. Don't let one hold up the rest.
        let timer = window.setTimeout(finish, 4000);

        function finish(): void {
            window.clearTimeout(timer);
            resolve();
        }

        utterance.onstart = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(finish, 5000 + (sentence.length * 150) / options.rate);
        };
        utterance.onend = finish;
        utterance.onerror = finish;

        // Left paused by some browsers after the page was in the background.
        // Only then: resuming one that isn't paused can clip the next words.
        if (speech.paused) {
            speech.resume();
        }

        speech.speak(utterance);
    });
}

/**
 * Plays an inaudible hum for the whole announcement, so the speaker stays
 * on between sentences. Left idle, many speakers (Bluetooth, TVs, laptops
 * saving power) switch off in the gap and wake too late, losing the first
 * word of the next sentence: "Winners" heard as "nners". Returns its stop.
 */
function holdSpeaker(): () => void {
    if (!audio || audio.state !== 'running') {
        return () => {};
    }

    try {
        const hum = audio.createOscillator();
        const gain = audio.createGain();

        // Below hearing, but not digital silence, which speakers sleep through.
        hum.frequency.value = 20;
        gain.gain.value = 0.002;
        hum.connect(gain).connect(audio.destination);
        hum.start();

        return () => {
            try {
                hum.stop();
                hum.disconnect();
            } catch {
                // Already stopped with its context.
            }
        };
    } catch {
        return () => {};
    }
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

        // Notes set now would all sound later, whenever it resumes.
        if (context.state !== 'running') {
            return;
        }

        [660, 880].forEach((frequency, index) => {
            const start = context.currentTime + index * 0.22;
            const tone = context.createOscillator();
            const gain = context.createGain();

            tone.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime((CHIME_VOLUME * options.volume) / 100, start + 0.03);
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

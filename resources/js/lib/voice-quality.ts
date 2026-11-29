type Voice = Pick<SpeechSynthesisVoice, 'name' | 'lang'>;

/** Joke voices Apple devices list among the English ones. */
const NOVELTY =
    /^(albert|bad news|bahh|bells|boing|bubbles|cellos|fred|good news|jester|junior|kathy|organ|ralph|superstar|trinoids|whisper|wobble|zarvox)\b/i;

/** Higher sounds more professional, announcing players here. */
function voiceQuality(voice: Voice): number {
    if (NOVELTY.test(voice.name)) {
        return -100;
    }

    let score = 0;

    if (/natural|neural/i.test(voice.name)) {
        score += 100;
    } else if (/premium/i.test(voice.name)) {
        score += 90;
    } else if (/enhanced|siri/i.test(voice.name)) {
        score += 80;
    } else if (/^google (us|uk) english/i.test(voice.name)) {
        score += 60;
    } else if (/^(samantha|ava|allison|karen|daniel|moira|serena)\b/i.test(voice.name)) {
        // Apple's better standard voices.
        score += 40;
    }

    if (/espeak|compact|eloquence/i.test(voice.name)) {
        score -= 50;
    }

    // Filipino English says Filipino names best.
    if (/^en[-_]PH/i.test(voice.lang)) {
        score += 15;
    } else if (/^en[-_]US/i.test(voice.lang)) {
        score += 10;
    } else if (/^en[-_]GB/i.test(voice.lang)) {
        score += 5;
    }

    return score;
}

/** Best first; equals keep the device's own order. */
export function bestVoicesFirst<T extends Voice>(voices: T[]): T[] {
    return [...voices].sort((a, b) => voiceQuality(b) - voiceQuality(a));
}

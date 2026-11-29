import { MonitorPlay } from 'lucide-react';

import { ShareQrCard } from '@/components/share-qr-card';
import { Button } from '@/components/ui/button';
import { display } from '@/routes/open-play';

/** The public live display: the same link every session, so the QR can stay up. */
export function OpenPlayDisplayQrCard() {
    const path = display().url;

    return (
        <ShareQrCard
            path={path}
            title="Live display"
            description="The public queue, courts and leaderboard. No sign-in, and the link never changes."
            downloadName="open-play-live-display-qr-code.png"
        >
            <Button type="button" size="sm" asChild>
                <a href={path} target="_blank" rel="noreferrer">
                    <MonitorPlay className="size-4" />
                    Open live display
                </a>
            </Button>
        </ShareQrCard>
    );
}

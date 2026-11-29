import { ShareQrCard } from '@/components/share-qr-card';
import { join as joinShow } from '@/routes/open-play';
import type { OpenPlaySession } from '@/types/booking';

export function OpenPlayJoinQrCard({ session }: { session: OpenPlaySession }) {
    return (
        <ShareQrCard
            path={joinShow(session).url}
            title="Registration QR code"
            description="Print or display this at the venue — scanning it lets players register themselves for this session."
            downloadName={`open-play-${session.id}-qr-code.png`}
        />
    );
}

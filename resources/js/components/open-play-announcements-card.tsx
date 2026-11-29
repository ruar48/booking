import { router } from '@inertiajs/react';
import { Volume2 } from 'lucide-react';
import { useState } from 'react';

import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { update as updateAnnouncements } from '@/routes/open-play/announcements';

/** The one switch for the voice on every device showing the live display. */
export function OpenPlayAnnouncementsCard({ sessionId, enabled }: { sessionId: number; enabled: boolean }) {
    const [saving, setSaving] = useState(false);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Volume2 className="size-5" />
                    Voice announcements
                </CardTitle>
                <CardDescription>
                    Spoken on every device showing the live display. Show score tells the next players to get ready;
                    Game done gives the result and calls players to the court.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <div className="flex items-center justify-between gap-4">
                    <Label htmlFor="announcements-enabled">{enabled ? 'On for all devices' : 'Off for all devices'}</Label>
                    <Switch
                        id="announcements-enabled"
                        checked={enabled}
                        disabled={saving}
                        onCheckedChange={(checked) =>
                            router.put(
                                updateAnnouncements(sessionId).url,
                                { enabled: checked },
                                {
                                    preserveScroll: true,
                                    preserveState: true,
                                    onStart: () => setSaving(true),
                                    onFinish: () => setSaving(false),
                                },
                            )
                        }
                    />
                </div>
            </CardContent>
        </Card>
    );
}

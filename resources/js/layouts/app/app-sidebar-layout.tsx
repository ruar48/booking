import { Head } from '@inertiajs/react';

import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { BottomNav } from '@/components/bottom-nav';
import { InertiaEffects } from '@/components/inertia-effects';
import { MessengerWidget } from '@/components/messenger-widget';
import { PageTransition } from '@/components/page-transition';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell variant="sidebar">
            <Head>
                <meta name="robots" content="noindex, nofollow" />
            </Head>
            <AppSidebar />
            <AppContent
                variant="sidebar"
                // clip, not hidden: hidden turns <main> into a scroll container
                // that never scrolls, which silently breaks position: sticky.
                className="overflow-x-clip pb-[calc(4rem+env(safe-area-inset-bottom))] md:pb-0"
            >
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <PageTransition className="flex flex-1 flex-col">{children}</PageTransition>
            </AppContent>
            <BottomNav />
            <MessengerWidget />
            <InertiaEffects />
        </AppShell>
    );
}

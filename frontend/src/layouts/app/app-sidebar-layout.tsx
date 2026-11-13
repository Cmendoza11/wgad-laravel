import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { FlashMessages } from '@/components/flash-messages';
import { useAuth } from '@/contexts/auth';
import { type BreadcrumbItem } from '@/types';
import { useEffect } from 'react';
import { useLocation } from 'react-router';

export default function AppSidebarLayout({ children, breadcrumbs = [] }: { children: React.ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    const { refresh } = useAuth();
    const { pathname } = useLocation();

    // Keep the notification bell current as the user moves between pages.
    useEffect(() => {
        refresh();
    }, [pathname, refresh]);

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <FlashMessages />
                {children}
            </AppContent>
        </AppShell>
    );
}

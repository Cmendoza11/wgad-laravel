import AppearanceToggleDropdown from '@/components/appearance-dropdown';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { NotificationBell } from '@/components/notification-bell';
import { Separator } from '@/components/ui/separator';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useUser } from '@/contexts/auth';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';

const roleLabels = { admin: 'Administrator', scorer: 'GAD Scorer', sender: 'Proponent' } as const;

export function AppSidebarHeader({ breadcrumbs = [] }: { breadcrumbs?: BreadcrumbItemType[] }) {
    const user = useUser();

    return (
        <header className="bg-background/85 supports-[backdrop-filter]:bg-background/70 sticky top-0 z-20 flex h-14 shrink-0 items-center gap-3 border-b px-4 backdrop-blur-md md:px-6 print:hidden">
            <div className="flex min-w-0 flex-1 items-center gap-2">
                <SidebarTrigger className="text-muted-foreground hover:text-foreground -ml-1.5" />
                <Separator orientation="vertical" className="mr-1 h-5" />
                <div className="min-w-0 truncate">
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>
            </div>
            <div className="flex items-center gap-1">
                <span className="border-primary/20 bg-primary/8 text-primary mr-2 hidden rounded-full border px-2.5 py-0.5 text-xs font-medium sm:inline-flex">
                    {roleLabels[user.role]}
                </span>
                <AppearanceToggleDropdown />
                <NotificationBell />
            </div>
        </header>
    );
}

import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuBadge, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useAuth } from '@/contexts/auth';
import { api } from '@/lib/api';
import { type NavGroup } from '@/types';
import { useEffect, useRef } from 'react';
import { Link, useLocation } from 'react-router';

function isActive(itemUrl: string, path: string, allUrls: string[]): boolean {
    if (path === itemUrl) return true;
    // Prefix match, unless a more specific nav item also matches (e.g. /admin vs /admin/users).
    return path.startsWith(itemUrl + '/') && !allUrls.some((u) => u !== itemUrl && u.startsWith(itemUrl) && path.startsWith(u));
}

/** Unread notifications that link to pages under this nav item (the most specific item wins, as for the highlight). */
function unreadFor(itemUrl: string, byPath: Record<string, number>, allUrls: string[]): number {
    return Object.entries(byPath).reduce((sum, [path, count]) => (isActive(itemUrl, path, allUrls) ? sum + count : sum), 0);
}

export function NavMain({ groups = [] }: { groups: NavGroup[] }) {
    const { pathname } = useLocation();
    const { notifications, refresh } = useAuth();
    const byPath = notifications?.by_path ?? {};
    const urls = groups.flatMap((g) => g.items.map((i) => i.url));

    // Opening the page a notification points to counts as seeing it: its badge goes away.
    const unreadHere = byPath[pathname.replace(/\/+$/, '') || '/'] ?? 0;
    const marking = useRef<string | null>(null);
    useEffect(() => {
        if (unreadHere === 0 || marking.current === pathname) return;
        marking.current = pathname;
        api.post('/notifications/read-path', { path: pathname })
            .then(() => refresh({ force: true }))
            .catch(() => undefined)
            .finally(() => {
                marking.current = null;
            });
    }, [pathname, unreadHere, refresh]);

    return (
        <>
            {groups.map((group) => (
                <SidebarGroup key={group.title} data-tour={`nav-${group.title.toLowerCase()}`} className="px-3 py-1.5">
                    <SidebarGroupLabel className="text-sidebar-foreground/55 text-[11px] font-semibold tracking-wider uppercase">
                        {group.title}
                    </SidebarGroupLabel>
                    <SidebarMenu className="gap-0.5">
                        {group.items.map((item) => {
                            const active = isActive(item.url, pathname, urls);
                            const unread = unreadFor(item.url, byPath, urls);
                            return (
                                <SidebarMenuItem key={item.title}>
                                    <SidebarMenuButton
                                        asChild
                                        isActive={active}
                                        tooltip={unread > 0 ? `${item.title} (${unread} new)` : item.title}
                                        className="data-[active=true]:bg-sidebar-primary/20 data-[active=true]:text-sidebar-accent-foreground h-9 data-[active=true]:font-medium data-[active=true]:[&>svg]:text-[color:var(--sidebar-primary)]"
                                    >
                                        <Link to={item.url} aria-label={unread > 0 ? `${item.title}, ${unread} new` : undefined}>
                                            {item.icon && <item.icon />}
                                            <span>{item.title}</span>
                                            {unread > 0 && (
                                                <span
                                                    aria-hidden
                                                    className="bg-destructive absolute top-1.5 left-6 hidden size-2 rounded-full group-data-[collapsible=icon]:block"
                                                />
                                            )}
                                        </Link>
                                    </SidebarMenuButton>
                                    {unread > 0 && (
                                        <SidebarMenuBadge
                                            aria-hidden
                                            className="bg-destructive top-2! right-2 rounded-full text-[11px] font-semibold text-white"
                                        >
                                            {unread > 9 ? '9+' : unread}
                                        </SidebarMenuBadge>
                                    )}
                                </SidebarMenuItem>
                            );
                        })}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </>
    );
}

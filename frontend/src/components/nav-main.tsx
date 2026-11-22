import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavGroup } from '@/types';
import { Link, useLocation } from 'react-router';

function isActive(itemUrl: string, path: string, allUrls: string[]): boolean {
    if (path === itemUrl) return true;
    // Prefix match, unless a more specific nav item also matches (e.g. /admin vs /admin/users).
    return path.startsWith(itemUrl + '/') && !allUrls.some((u) => u !== itemUrl && u.startsWith(itemUrl) && path.startsWith(u));
}

export function NavMain({ groups = [] }: { groups: NavGroup[] }) {
    const { pathname } = useLocation();
    const urls = groups.flatMap((g) => g.items.map((i) => i.url));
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
                            return (
                                <SidebarMenuItem key={item.title}>
                                    <SidebarMenuButton
                                        asChild
                                        isActive={active}
                                        tooltip={item.title}
                                        className="data-[active=true]:bg-sidebar-primary/20 data-[active=true]:text-sidebar-accent-foreground h-9 data-[active=true]:font-medium data-[active=true]:[&>svg]:text-[color:var(--sidebar-primary)]"
                                    >
                                        <Link to={item.url}>
                                            {item.icon && <item.icon />}
                                            <span>{item.title}</span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            );
                        })}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </>
    );
}

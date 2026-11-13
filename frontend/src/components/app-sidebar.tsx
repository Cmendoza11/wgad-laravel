import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useUser } from '@/contexts/auth';
import { type NavGroup, type Role } from '@/types';
import { Building2, ClipboardCheck, FileText, LayoutGrid, ListChecks, ScrollText, Send, Settings2, Users } from 'lucide-react';
import { Link } from 'react-router';
import AppLogo from './app-logo';

const navByRole: Record<Role, NavGroup[]> = {
    admin: [
        { title: 'Overview', items: [{ title: 'Dashboard', url: '/admin', icon: LayoutGrid }] },
        {
            title: 'Evaluation',
            items: [
                { title: 'Proposals', url: '/admin/proposals', icon: FileText },
                { title: 'Scoring', url: '/scoring', icon: ClipboardCheck },
            ],
        },
        {
            title: 'Administration',
            items: [
                { title: 'Users', url: '/admin/users', icon: Users },
                { title: 'Colleges & Offices', url: '/admin/offices', icon: Building2 },
                { title: 'GAD Checklist', url: '/admin/questions', icon: ListChecks },
            ],
        },
        {
            title: 'System',
            items: [
                { title: 'Audit Logs', url: '/admin/audit-logs', icon: ScrollText },
                { title: 'Settings', url: '/admin/settings', icon: Settings2 },
            ],
        },
    ],
    scorer: [{ title: 'Evaluation', items: [{ title: 'My Proposals', url: '/scoring', icon: ClipboardCheck }] }],
    sender: [{ title: 'Proposals', items: [{ title: 'My Proposals', url: '/sender', icon: Send }] }],
};

export function AppSidebar() {
    const user = useUser();

    return (
        <Sidebar collapsible="icon" variant="sidebar" className="border-sidebar-border border-r">
            <SidebarHeader className="border-sidebar-border h-14 justify-center border-b px-3 py-0 group-data-[collapsible=icon]:px-2">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild className="hover:bg-sidebar-accent/60 h-11">
                            <Link to="/dashboard">
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent className="gap-1 py-3">
                <NavMain groups={navByRole[user.role] ?? []} />
            </SidebarContent>

            <SidebarFooter className="border-sidebar-border border-t p-3 group-data-[collapsible=icon]:p-2">
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useUser } from '@/contexts/auth';
import { type NavGroup, type Role } from '@/types';
import {
    Bug,
    Building2,
    CheckCircle2,
    ClipboardCheck,
    FileStack,
    FileText,
    FolderArchive,
    Inbox,
    LayoutGrid,
    ListChecks,
    ScrollText,
    Send,
    Settings2,
    Trash2,
    Users,
    UsersRound,
} from 'lucide-react';
import { Link } from 'react-router';
import AppLogo from './app-logo';

const navByRole: Record<Role, NavGroup[]> = {
    admin: [
        { title: 'Overview', items: [{ title: 'Dashboard', url: '/admin', icon: LayoutGrid }] },
        // Administrators monitor and manage the evaluation; the scoring itself belongs to the scorers.
        {
            title: 'Monitoring',
            items: [
                { title: 'Proposals', url: '/admin/proposals', icon: FileText },
                { title: 'File Manager', url: '/admin/files', icon: FolderArchive },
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
                { title: 'Error Logs', url: '/admin/error-logs', icon: Bug },
                { title: 'Recycle Bin', url: '/admin/recycle-bin', icon: Trash2 },
                { title: 'Settings', url: '/admin/settings', icon: Settings2 },
            ],
        },
    ],
    // Sub-categories in the order of the work: what comes in, the scoring, then what is kept.
    scorer: [
        {
            title: 'Inbox',
            items: [{ title: 'Proposals', url: '/scoring/proposals', icon: Inbox }],
        },
        {
            title: 'Scoring',
            items: [
                { title: 'To score', url: '/scoring', icon: ClipboardCheck },
                { title: 'Scored proposals', url: '/scoring/history', icon: CheckCircle2 },
            ],
        },
        {
            title: 'Archive',
            items: [{ title: 'Recently deleted', url: '/scoring/deleted', icon: Trash2 }],
        },
    ],
    sender: [
        {
            title: 'Submit',
            items: [{ title: 'My Proposals', url: '/sender', icon: Send }],
        },
        {
            title: 'Records',
            items: [{ title: 'Submitted Proposals', url: '/sender/proposals', icon: FileStack }],
        },
    ],
};

/** The main scorer also manages the other scorers' work. */
const teamReview = { title: 'Team review', url: '/scoring/team', icon: UsersRound };

function navFor(role: Role, isMainScorer: boolean): NavGroup[] {
    const groups = navByRole[role] ?? [];
    if (role !== 'scorer' || !isMainScorer) {
        return groups;
    }

    // Team review sits in the Inbox, under the proposals the main scorer shares out.
    return groups.map((group, index) => (index === 0 ? { ...group, items: [...group.items, teamReview] } : group));
}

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
                <NavMain groups={navFor(user.role, Boolean(user.is_main_scorer))} />
            </SidebarContent>

            <SidebarFooter className="border-sidebar-border border-t p-3 group-data-[collapsible=icon]:p-2">
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

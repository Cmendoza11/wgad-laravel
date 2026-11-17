import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useAuth } from '@/contexts/auth';
import { useConfirm } from '@/contexts/confirm';
import { api, toAppPath } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type AppNotification } from '@/types';
import { Bell } from 'lucide-react';
import { useNavigate } from 'react-router';

export function NotificationBell() {
    const { notifications, refresh } = useAuth();
    const navigate = useNavigate();
    const confirm = useConfirm();
    if (!notifications) return null;

    const { unread, items } = notifications;

    const open = async (n: AppNotification) => {
        const res = await api.post<{ url: string | null }>(`/notifications/${n.id}/read`);
        await refresh({ force: true });
        if (res.data.url) navigate(toAppPath(res.data.url));
    };

    const markAllRead = async () => {
        const ok = await confirm({
            title: `Mark all ${unread} notification(s) as read?`,
            description: 'They stay in the list, without the unread highlight.',
            confirmLabel: 'Mark as read',
        });
        if (!ok) return;
        await api.post('/notifications/read-all');
        await refresh({ force: true });
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon" className="relative" aria-label={`Notifications (${unread} unread)`}>
                    <Bell className="size-5" />
                    {unread > 0 && (
                        <span className="absolute -top-0.5 -right-0.5 flex min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] leading-4 font-semibold text-white">
                            {unread > 9 ? '9+' : unread}
                        </span>
                    )}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-80">
                <div className="flex items-center justify-between px-2 py-1.5">
                    <DropdownMenuLabel className="p-0">Notifications</DropdownMenuLabel>
                    {unread > 0 && (
                        <button type="button" className="text-primary text-xs font-medium hover:underline" onClick={markAllRead}>
                            Mark all read
                        </button>
                    )}
                </div>
                <DropdownMenuSeparator />
                {items.length === 0 ? (
                    <p className="text-muted-foreground px-3 py-6 text-center text-sm">No notifications yet</p>
                ) : (
                    <ul className="max-h-96 overflow-y-auto">
                        {items.map((n) => (
                            <li key={n.id}>
                                <button
                                    type="button"
                                    onClick={() => open(n)}
                                    className={cn(
                                        'hover:bg-accent w-full rounded-sm px-3 py-2 text-left',
                                        !n.read && 'bg-blue-50/60 dark:bg-blue-950/40',
                                    )}
                                >
                                    <span className="flex items-center gap-2 text-sm font-medium">
                                        {!n.read && <span className="size-2 shrink-0 rounded-full bg-blue-600" aria-label="Unread" />}
                                        {n.title}
                                    </span>
                                    <span className="text-muted-foreground mt-0.5 line-clamp-2 block text-xs">{n.message}</span>
                                    <span className="text-muted-foreground mt-1 block text-[11px]">{formatDate(n.created_at, true)}</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

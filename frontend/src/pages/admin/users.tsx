import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useUser } from '@/contexts/auth';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { type Office, type Option, type Paginated, type User } from '@/types';
import { CheckCircle2, Clock } from 'lucide-react';

interface UsersData {
    users: Paginated<User>;
    roles: Option[];
    offices: Office[];
    maxActiveScorers: number;
    activeScorers: number;
}

type Filters = { search?: string; role?: string; status?: string; office_id?: string; page?: string };

export default function Users() {
    const me = useUser();
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<UsersData>(`/admin/users${query ? `?${query}` : ''}`);
    const { run, pending } = useAction();

    const update = (user: User, changes: Partial<Pick<User, 'is_active' | 'role' | 'office_id'>>, confirmText?: string) => {
        if (confirmText && !window.confirm(confirmText)) return;
        run(
            () => api.patch(`/admin/users/${user.id}`, changes),
            () => reload({ silent: true }),
        );
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Users', href: '/admin/users' }]}>
            <Head title="Users" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Administration"
                    title="Users"
                    description={
                        <>
                            Approve new registrations and manage roles.
                            {data && ` Active GAD scorers: ${data.activeScorers} of ${data.maxActiveScorers} allowed.`}
                        </>
                    }
                />
                <Card className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search name or email" />
                            <NativeSelect label="All roles" value={filters.role} options={data?.roles ?? []} onChange={(v) => setFilter('role', v)} />
                            <NativeSelect
                                label="Any status"
                                value={filters.status}
                                options={[
                                    { value: 'pending', label: 'Pending approval' },
                                    { value: 'active', label: 'Active' },
                                ]}
                                onChange={(v) => setFilter('status', v)}
                            />
                            <NativeSelect
                                label="All colleges & offices"
                                value={filters.office_id}
                                options={(data?.offices ?? []).map((o) => ({ value: String(o.id), label: `${o.code} – ${o.name}` }))}
                                onChange={(v) => setFilter('office_id', v)}
                            />
                        </FilterBar>
                    </div>

                    {!data ? (
                        <PageState error={error} onRetry={() => reload()} />
                    ) : (
                        <>
                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead className="text-muted-foreground border-b text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-4 font-medium">Name</th>
                                            <th className="py-2 pr-4 font-medium">Role</th>
                                            <th className="py-2 pr-4 font-medium">College / office</th>
                                            <th className="py-2 pr-4 font-medium">Status</th>
                                            <th className="py-2 pr-4 font-medium">Registered</th>
                                            <th className="py-2 pr-4 font-medium">Last login</th>
                                            <th className="py-2 text-right font-medium">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.users.data.map((u) => {
                                            const isSelf = u.id === me.id;
                                            return (
                                                <tr key={u.id}>
                                                    <td className="py-3 pr-4">
                                                        <p className="font-medium">{u.name}</p>
                                                        <p className="text-muted-foreground text-xs">{u.email}</p>
                                                    </td>
                                                    <td className="py-3 pr-4">
                                                        <select
                                                            aria-label={`Role for ${u.name}`}
                                                            value={u.role}
                                                            disabled={isSelf || pending}
                                                            onChange={(e) =>
                                                                update(
                                                                    u,
                                                                    { role: e.target.value as User['role'] },
                                                                    `Change ${u.name}'s role to ${data.roles.find((r) => r.value === e.target.value)?.label ?? e.target.value}?`,
                                                                )
                                                            }
                                                            className="native-select h-8"
                                                        >
                                                            {data.roles.map((r) => (
                                                                <option key={r.value} value={r.value}>
                                                                    {r.label}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </td>
                                                    <td className="py-3 pr-4">
                                                        <select
                                                            aria-label={`College or office of ${u.name}`}
                                                            value={u.office_id ?? ''}
                                                            disabled={pending}
                                                            onChange={(e) => update(u, { office_id: e.target.value ? Number(e.target.value) : null })}
                                                            className="native-select h-8 max-w-48"
                                                        >
                                                            <option value="">None</option>
                                                            {data.offices.map((o) => (
                                                                <option key={o.id} value={o.id} disabled={!o.is_active && o.id !== u.office_id}>
                                                                    {o.code}
                                                                    {o.is_active ? '' : ' (inactive)'}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </td>
                                                    <td className="py-3 pr-4">
                                                        {u.is_active ? (
                                                            <span className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400">
                                                                <CheckCircle2 className="size-4" /> Active
                                                            </span>
                                                        ) : (
                                                            <span className="inline-flex items-center gap-1 text-amber-700 dark:text-amber-400">
                                                                <Clock className="size-4" /> Pending
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="py-3 pr-4 whitespace-nowrap">{formatDate(u.created_at)}</td>
                                                    <td className="py-3 pr-4 whitespace-nowrap">{formatDate(u.last_login_at, true)}</td>
                                                    <td className="py-3 text-right">
                                                        {isSelf ? (
                                                            <span className="text-muted-foreground text-xs">You</span>
                                                        ) : u.is_active ? (
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                disabled={pending}
                                                                onClick={() =>
                                                                    update(u, { is_active: false }, `Deactivate ${u.name}? They will be signed out.`)
                                                                }
                                                            >
                                                                Deactivate
                                                            </Button>
                                                        ) : (
                                                            <Button size="sm" disabled={pending} onClick={() => update(u, { is_active: true })}>
                                                                Approve
                                                            </Button>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                        {data.users.data.length === 0 && (
                                            <tr>
                                                <td colSpan={7} className="text-muted-foreground py-8 text-center">
                                                    No users match these filters.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.users} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}

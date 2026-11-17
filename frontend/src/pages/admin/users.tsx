import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUser } from '@/contexts/auth';
import { type ConfirmOptions, useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { type Office, type Option, type Paginated, type User } from '@/types';
import { type AxiosResponse } from 'axios';
import { CheckCircle2, Clock, KeyRound, LoaderCircle, Mail, MoreHorizontal, Pencil, Plus, RotateCcw, Trash2, UserX } from 'lucide-react';
import { type FormEventHandler, useState } from 'react';

/** A row of the list: can_delete mirrors the server's rule (no proposals on record, not yourself). */
type UserRow = User & { can_delete?: boolean; google_id?: string | null; deleted_at?: string | null };

type UserForm = { name: string; email: string; role: string; office_id: string; is_active: boolean };

const blank: UserForm = { name: '', email: '', role: 'sender', office_id: '', is_active: true };

interface UsersData {
    users: Paginated<UserRow>;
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
    const { success } = useFlash();
    const [editing, setEditing] = useState<UserRow | 'new' | null>(null);
    const form = useForm<UserForm>(blank);
    const confirm = useConfirm();
    const refresh = () => reload({ silent: true });

    const open = (user: UserRow | 'new') => {
        form.setData(
            user === 'new'
                ? blank
                : {
                      name: user.name,
                      email: user.email,
                      role: user.role,
                      office_id: user.office_id ? String(user.office_id) : '',
                      is_active: user.is_active,
                  },
        );
        form.clearErrors();
        setEditing(user);
    };

    const save: FormEventHandler = async (e) => {
        e.preventDefault();
        const isNew = editing === 'new';
        const ok = await confirm({
            title: isNew ? `Create an account for ${form.data.name || 'this person'}?` : `Save changes to ${form.data.name || 'this account'}?`,
            description: isNew
                ? `A one-time password is e-mailed to ${form.data.email || 'their address'}; they choose their own at the first sign-in.`
                : 'The new details apply from their next request.',
            confirmLabel: isNew ? 'Create account' : 'Save changes',
        });
        if (!ok) return;
        const onSuccess = (res: AxiosResponse<{ message: string }>) => {
            success(res.data.message);
            setEditing(null);
            refresh();
        };
        if (editing === 'new') {
            form.post('/admin/users', { onSuccess });
        } else if (editing) {
            // Role and status of your own account cannot change (the server refuses it too).
            const { name, email, role, office_id } = form.data;
            const isSelf = editing.id === me.id;
            run(
                () => api.patch(`/admin/users/${editing.id}`, isSelf ? { name, email } : { name, email, role, office_id: office_id || null }),
                () => {
                    setEditing(null);
                    refresh();
                },
            );
        }
    };

    const remove = async (user: UserRow) => {
        const ok = await confirm({
            title: `Delete ${user.name} (${user.email})?`,
            description:
                'They can no longer sign in. Their proposals, scores and history are kept, and you can restore the account under Status → Deleted.',
            confirmLabel: 'Delete account',
            tone: 'destructive',
        });
        if (!ok) return;
        run(() => api.delete(`/admin/users/${user.id}`), refresh);
    };

    const restore = async (user: UserRow) => {
        const ok = await confirm({
            title: `Restore ${user.name}?`,
            description: 'The account comes back as pending until you approve it.',
            confirmLabel: 'Restore',
        });
        if (!ok) return;
        run(() => api.post(`/admin/users/${user.id}/restore`), refresh);
    };

    const update = async (user: User, changes: Partial<Pick<User, 'is_active' | 'role' | 'office_id'>>, question: ConfirmOptions) => {
        if (!(await confirm(question))) return;
        run(
            () => api.patch(`/admin/users/${user.id}`, changes),
            () => reload({ silent: true }),
        );
    };

    const sendOneTimePassword = async (user: User) => {
        const ok = await confirm({
            title: `E-mail a new one-time password to ${user.name}?`,
            description: 'The previous one stops working right away.',
            confirmLabel: 'Send password',
        });
        if (!ok) return;
        run(
            () => api.post(`/admin/users/${user.id}/one-time-password`),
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
                    actions={
                        <Button onClick={() => open('new')}>
                            <Plus className="size-4" /> Add user
                        </Button>
                    }
                    description={
                        <>
                            Add, edit, approve and remove accounts. New accounts receive a one-time password by e-mail.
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
                                    { value: 'deleted', label: 'Deleted' },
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
                                            const isDeleted = Boolean(u.deleted_at);
                                            return (
                                                <tr key={u.id} className={isDeleted ? 'opacity-70' : undefined}>
                                                    <td className="py-3 pr-4">
                                                        <p className="flex items-center gap-1.5 font-medium">
                                                            {u.name}
                                                            {u.google_id && (
                                                                <span
                                                                    className="text-muted-foreground rounded border px-1 text-[10px] font-semibold"
                                                                    title="Signs in with Google"
                                                                >
                                                                    G
                                                                </span>
                                                            )}
                                                        </p>
                                                        <p className="text-muted-foreground text-xs">{u.email}</p>
                                                    </td>
                                                    <td className="py-3 pr-4">
                                                        <select
                                                            aria-label={`Role for ${u.name}`}
                                                            value={u.role}
                                                            disabled={isSelf || isDeleted || pending}
                                                            onChange={(e) =>
                                                                update(
                                                                    u,
                                                                    { role: e.target.value as User['role'] },
                                                                    {
                                                                        title: `Change ${u.name}'s role to ${data.roles.find((r) => r.value === e.target.value)?.label ?? e.target.value}?`,
                                                                        description: 'Their menus and permissions change from their next request.',
                                                                        confirmLabel: 'Change role',
                                                                    },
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
                                                            disabled={isDeleted || pending}
                                                            onChange={(e) =>
                                                                update(
                                                                    u,
                                                                    { office_id: e.target.value ? Number(e.target.value) : null },
                                                                    {
                                                                        title: `Move ${u.name} to ${data.offices.find((o) => o.id === Number(e.target.value))?.code ?? 'no college/office'}?`,
                                                                        description:
                                                                            'New proposals they file are listed under this unit. Earlier proposals keep theirs.',
                                                                        confirmLabel: 'Move',
                                                                    },
                                                                )
                                                            }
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
                                                        {isDeleted ? (
                                                            <span
                                                                className="text-muted-foreground inline-flex items-center gap-1"
                                                                title={`Deleted ${formatDate(u.deleted_at ?? null, true)}`}
                                                            >
                                                                <UserX className="size-4" /> Deleted
                                                            </span>
                                                        ) : u.is_active && u.must_change_password ? (
                                                            <span
                                                                className="inline-flex items-center gap-1 text-sky-700 dark:text-sky-400"
                                                                title="Approved; has not replaced the e-mailed one-time password yet"
                                                            >
                                                                <KeyRound className="size-4" /> Awaiting first sign-in
                                                            </span>
                                                        ) : u.is_active ? (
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
                                                        <div className="flex items-center justify-end gap-2">
                                                            {isDeleted ? (
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="w-28"
                                                                    disabled={pending}
                                                                    onClick={() => restore(u)}
                                                                >
                                                                    <RotateCcw className="size-4" /> Restore
                                                                </Button>
                                                            ) : isSelf ? (
                                                                <span className="text-muted-foreground inline-flex w-28 justify-center text-xs">
                                                                    You
                                                                </span>
                                                            ) : u.is_active ? (
                                                                <Button
                                                                    size="sm"
                                                                    variant="outline"
                                                                    className="w-28"
                                                                    disabled={pending}
                                                                    onClick={() =>
                                                                        update(
                                                                            u,
                                                                            { is_active: false },
                                                                            {
                                                                                title: `Deactivate ${u.name}?`,
                                                                                description:
                                                                                    'They are signed out and cannot sign in until you activate the account again.',
                                                                                confirmLabel: 'Deactivate',
                                                                                tone: 'destructive',
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    Deactivate
                                                                </Button>
                                                            ) : (
                                                                <Button
                                                                    size="sm"
                                                                    className="w-28"
                                                                    disabled={pending}
                                                                    onClick={() =>
                                                                        update(
                                                                            u,
                                                                            { is_active: true },
                                                                            {
                                                                                title: `Approve ${u.name}?`,
                                                                                description:
                                                                                    'They can sign in. If they have no password yet, a one-time password is e-mailed to them.',
                                                                                confirmLabel: 'Approve',
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    Approve
                                                                </Button>
                                                            )}

                                                            {isDeleted ? (
                                                                <span className="size-8" aria-hidden="true" />
                                                            ) : (
                                                                <DropdownMenu>
                                                                    <DropdownMenuTrigger asChild>
                                                                        <Button
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            className="size-8"
                                                                            aria-label={`More actions for ${u.name}`}
                                                                        >
                                                                            <MoreHorizontal className="size-4" />
                                                                        </Button>
                                                                    </DropdownMenuTrigger>
                                                                    <DropdownMenuContent align="end" className="w-56">
                                                                        <DropdownMenuItem onClick={() => open(u)}>
                                                                            <Pencil className="size-4" /> Edit details
                                                                        </DropdownMenuItem>
                                                                        {u.is_active && u.must_change_password && !isSelf && (
                                                                            <DropdownMenuItem onClick={() => sendOneTimePassword(u)}>
                                                                                <Mail className="size-4" /> Send one-time password
                                                                            </DropdownMenuItem>
                                                                        )}
                                                                        {!isSelf && (
                                                                            <>
                                                                                <DropdownMenuSeparator />
                                                                                <DropdownMenuItem
                                                                                    disabled={!u.can_delete}
                                                                                    onClick={() => remove(u)}
                                                                                    className="text-red-600 focus:text-red-700 dark:text-red-400"
                                                                                >
                                                                                    <Trash2 className="size-4" />
                                                                                    {u.can_delete ? 'Delete account' : 'Delete (still grading)'}
                                                                                </DropdownMenuItem>
                                                                            </>
                                                                        )}
                                                                    </DropdownMenuContent>
                                                                </DropdownMenu>
                                                            )}
                                                        </div>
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

            <Dialog open={editing !== null} onOpenChange={(isOpen) => !isOpen && setEditing(null)}>
                <DialogContent>
                    <form onSubmit={save} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>{editing === 'new' ? 'Add a user' : `Edit ${editing?.name ?? ''}`}</DialogTitle>
                            <DialogDescription>
                                {editing === 'new'
                                    ? 'Nobody types a password here: an active account is e-mailed a one-time password right away, a pending one when you approve it.'
                                    : 'Changing the e-mail also unlinks the Google account; the user links Google again on the next Google sign-in.'}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-2">
                            <Label htmlFor="user-name">Full name</Label>
                            <Input
                                id="user-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                required
                                maxLength={255}
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="user-email">E-mail address</Label>
                            <Input
                                id="user-email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) => form.setData('email', e.target.value)}
                                required
                                maxLength={255}
                            />
                            <InputError message={form.errors.email} />
                        </div>

                        {editing !== null && (editing === 'new' || editing.id !== me.id) && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid min-w-0 gap-2">
                                    <Label htmlFor="user-role">Role</Label>
                                    <select
                                        id="user-role"
                                        value={form.data.role}
                                        onChange={(e) => form.setData('role', e.target.value)}
                                        className="native-select h-9 w-full min-w-0"
                                    >
                                        {(data?.roles ?? []).map((r) => (
                                            <option key={r.value} value={r.value}>
                                                {r.label}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={form.errors.role} />
                                </div>
                                <div className="grid min-w-0 gap-2">
                                    <Label htmlFor="user-office">College / office{form.data.role === 'sender' ? '' : ' (optional)'}</Label>
                                    <select
                                        id="user-office"
                                        value={form.data.office_id}
                                        onChange={(e) => form.setData('office_id', e.target.value)}
                                        className="native-select h-9 w-full min-w-0"
                                    >
                                        <option value="">None</option>
                                        {(data?.offices ?? [])
                                            .filter((o) => o.is_active || String(o.id) === form.data.office_id)
                                            .map((o) => (
                                                <option key={o.id} value={o.id}>
                                                    {o.code} – {o.name}
                                                </option>
                                            ))}
                                    </select>
                                    <InputError message={form.errors.office_id} />
                                </div>
                            </div>
                        )}

                        {editing === 'new' && (
                            <div className="flex items-start gap-3 rounded-md border p-3">
                                <Checkbox
                                    id="user-active"
                                    checked={form.data.is_active}
                                    onCheckedChange={(v) => form.setData('is_active', v === true)}
                                    className="mt-0.5"
                                />
                                <div className="grid gap-1">
                                    <Label htmlFor="user-active">Approve now</Label>
                                    <p className="text-muted-foreground text-xs">
                                        {form.data.is_active
                                            ? 'The account is active and its one-time password is e-mailed now.'
                                            : 'The account stays pending until you approve it.'}
                                    </p>
                                </div>
                            </div>
                        )}

                        <InputError message={form.errors.user ?? form.errors.form} />

                        <DialogFooter>
                            <DialogClose asChild>
                                <Button type="button" variant="outline">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button type="submit" disabled={form.processing || pending}>
                                {(form.processing || pending) && <LoaderCircle className="size-4 animate-spin" />}
                                {editing === 'new' ? 'Add user' : 'Save changes'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

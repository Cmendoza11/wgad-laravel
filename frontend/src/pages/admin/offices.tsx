import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { cn } from '@/lib/utils';
import { type Office } from '@/types';
import { type AxiosResponse } from 'axios';
import { LoaderCircle, Pencil, Plus, Trash2 } from 'lucide-react';
import { type FormEventHandler, useState } from 'react';

type OfficeForm = { name: string; code: string; is_active: boolean };

const blank: OfficeForm = { name: '', code: '', is_active: true };

export default function Offices() {
    const { data, error, reload } = useApi<{ offices: Office[] }>('/admin/offices');
    const { success } = useFlash();
    const { run, pending } = useAction();
    const confirm = useConfirm();
    const [editing, setEditing] = useState<Office | 'new' | null>(null);
    const form = useForm<OfficeForm>(blank);
    const refresh = () => reload({ silent: true });

    const open = (office: Office | 'new') => {
        form.setData(office === 'new' ? blank : { name: office.name, code: office.code, is_active: office.is_active ?? true });
        form.clearErrors();
        setEditing(office);
    };

    const save: FormEventHandler = async (e) => {
        e.preventDefault();
        const isNew = editing === 'new';
        const ok = await confirm({
            title: isNew ? `Add ${form.data.name || 'this unit'}?` : `Save changes to ${form.data.name || 'this unit'}?`,
            description: isNew
                ? 'Proponents will be able to pick it when they register and when they file a proposal.'
                : 'The new name and code show everywhere this unit is used, including earlier proposals.',
            confirmLabel: isNew ? 'Add unit' : 'Save changes',
        });
        if (!ok) return;
        const onSuccess = (res: AxiosResponse<{ message: string }>) => {
            success(res.data.message);
            setEditing(null);
            refresh();
        };
        if (editing === 'new') form.post('/admin/offices', { onSuccess });
        else if (editing) form.put(`/admin/offices/${editing.id}`, { onSuccess });
    };

    const toggle = async (office: Office) => {
        const action = office.is_active ? 'Deactivate' : 'Activate';
        const ok = await confirm({
            title: `${action} ${office.name}?`,
            description: office.is_active
                ? 'It will no longer be offered on forms; existing accounts and proposals keep it.'
                : 'It will be offered again when proponents register and file proposals.',
            confirmLabel: action,
            tone: office.is_active ? 'destructive' : 'default',
        });
        if (!ok) return;
        run(() => api.put(`/admin/offices/${office.id}`, { name: office.name, code: office.code, is_active: !office.is_active }), refresh);
    };

    const remove = async (office: Office) => {
        const ok = await confirm({
            title: `Delete ${office.name}?`,
            description: 'It is moved to the Recycle Bin, where it can be restored.',
            confirmLabel: 'Delete',
            tone: 'destructive',
        });
        if (!ok) return;
        run(() => api.delete(`/admin/offices/${office.id}`), refresh);
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Colleges & Offices', href: '/admin/offices' }]}>
            <Head title="Colleges & Offices" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Administration"
                    title="Colleges & offices"
                    description="Proponents pick their unit when they register and file each proposal under one, so reports can be grouped by college or office. A unit in use can be deactivated but not deleted."
                    actions={
                        <Button onClick={() => open('new')}>
                            <Plus className="size-4" /> Add unit
                        </Button>
                    }
                />
                <Card className="overflow-hidden">
                    {!data ? (
                        <PageState error={error} onRetry={() => reload()} />
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="data-table">
                                <thead className="text-muted-foreground border-b text-left text-xs">
                                    <tr>
                                        <th className="py-2 pr-4 font-medium">Code</th>
                                        <th className="py-2 pr-4 font-medium">Name</th>
                                        <th className="py-2 pr-4 text-right font-medium">Accounts</th>
                                        <th className="py-2 pr-4 text-right font-medium">Proposals</th>
                                        <th className="py-2 pr-4 font-medium">Status</th>
                                        <th className="py-2 text-right font-medium">
                                            <span className="sr-only">Actions</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {data.offices.map((o) => {
                                        const inUse = (o.users_count ?? 0) + (o.proposals_count ?? 0) > 0;
                                        return (
                                            <tr key={o.id} className={cn(!o.is_active && 'opacity-60')}>
                                                <td className="py-3 pr-4 font-semibold">{o.code}</td>
                                                <td className="py-3 pr-4">{o.name}</td>
                                                <td className="py-3 pr-4 text-right tabular-nums">{o.users_count ?? 0}</td>
                                                <td className="py-3 pr-4 text-right tabular-nums">{o.proposals_count ?? 0}</td>
                                                <td className="py-3 pr-4">
                                                    <span
                                                        className={cn(
                                                            'inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-medium',
                                                            o.is_active
                                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'
                                                                : 'text-muted-foreground bg-muted',
                                                        )}
                                                    >
                                                        <span
                                                            className={cn(
                                                                'size-1.5 rounded-full',
                                                                o.is_active ? 'bg-emerald-500' : 'bg-muted-foreground/60',
                                                            )}
                                                        />
                                                        {o.is_active ? 'Active' : 'Inactive'}
                                                    </span>
                                                </td>
                                                <td className="py-3 text-right whitespace-nowrap">
                                                    <Button variant="ghost" size="icon" onClick={() => open(o)} aria-label={`Edit ${o.name}`}>
                                                        <Pencil className="size-4" />
                                                    </Button>
                                                    <Button variant="outline" size="sm" disabled={pending} onClick={() => toggle(o)}>
                                                        {o.is_active ? 'Deactivate' : 'Activate'}
                                                    </Button>
                                                    {!inUse && (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            disabled={pending}
                                                            onClick={() => remove(o)}
                                                            aria-label={`Delete ${o.name}`}
                                                            className="text-red-600 hover:text-red-700"
                                                        >
                                                            <Trash2 className="size-4" />
                                                        </Button>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                    {data.offices.length === 0 && (
                                        <tr>
                                            <td colSpan={6} className="text-muted-foreground py-8 text-center">
                                                No colleges or offices yet. Add the units of the campus so proponents can choose theirs.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Card>
            </div>

            <Dialog open={editing !== null} onOpenChange={(isOpen) => !isOpen && setEditing(null)}>
                <DialogContent>
                    <form onSubmit={save} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>{editing === 'new' ? 'Add a college or office' : `Edit ${editing?.code ?? ''}`}</DialogTitle>
                            <DialogDescription>The code is a short label shown in lists and reports (e.g. CBM).</DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2">
                            <Label htmlFor="office-name">Name</Label>
                            <Input
                                id="office-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="College of Business and Management"
                                required
                                maxLength={150}
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2 sm:w-48">
                            <Label htmlFor="office-code">Code</Label>
                            <Input
                                id="office-code"
                                value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())}
                                placeholder="CBM"
                                required
                                maxLength={20}
                            />
                            <InputError message={form.errors.code} />
                        </div>
                        <div className="flex items-center gap-3">
                            <Checkbox
                                id="office-active"
                                checked={form.data.is_active}
                                onCheckedChange={(v) => form.setData('is_active', v === true)}
                            />
                            <Label htmlFor="office-active">Active (offered on forms)</Label>
                        </div>
                        <InputError message={form.errors.form} />
                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button type="button" variant="outline">
                                    Cancel
                                </Button>
                            </DialogClose>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                                Save
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

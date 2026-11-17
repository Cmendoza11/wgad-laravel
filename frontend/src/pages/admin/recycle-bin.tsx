import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useConfirm } from '@/contexts/confirm';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { type Paginated } from '@/types';
import { Building2, CheckCircle2, FileText, RotateCcw, Trash2, UserRound } from 'lucide-react';

type RecordType = 'user' | 'proposal' | 'office';

interface DeletedRecord {
    id: number;
    type: RecordType;
    label: string;
    deleted_at: string;
    deleted_by: { id: number; name: string } | null;
    restored_at: string | null;
    restored_by: { id: number; name: string } | null;
    can_restore: boolean;
}

interface RecycleBinData {
    records: Paginated<DeletedRecord>;
    waiting: number;
}

type Filters = { type?: string; status?: string; search?: string; page?: string };

const TYPES: Record<RecordType, { label: string; icon: typeof UserRound }> = {
    user: { label: 'Account', icon: UserRound },
    proposal: { label: 'Proposal', icon: FileText },
    office: { label: 'College / office', icon: Building2 },
};

/**
 * Admin → Recycle Bin: every deleted account, proposal and college/office, kept in their own table
 * (deleted_records) so they can be restored.
 */
export default function RecycleBin() {
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<RecycleBinData>(`/admin/recycle-bin${query ? `?${query}` : ''}`);
    const { run, pending } = useAction();
    const confirm = useConfirm();

    const restore = async (record: DeletedRecord) => {
        const ok = await confirm({
            title: `Restore ${TYPES[record.type].label.toLowerCase()} "${record.label}"?`,
            description:
                record.type === 'user'
                    ? 'The account comes back as pending until you approve it.'
                    : 'It comes back to its lists exactly as it was when it was deleted.',
            confirmLabel: 'Restore',
        });
        if (!ok) return;
        run(
            () => api.post(`/admin/recycle-bin/${record.id}/restore`),
            () => reload({ silent: true }),
        );
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Recycle Bin', href: '/admin/recycle-bin' }]}>
            <Head title="Recycle Bin" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="System"
                    title="Recycle Bin"
                    description={
                        <>
                            Deleted accounts, proposals and colleges/offices are kept here with who deleted them and when. Restore anything deleted by
                            mistake.
                            {data && ` ${data.waiting} item(s) can be restored.`}
                        </>
                    }
                />

                <Card className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search by name or title" />
                            <NativeSelect
                                label="Everything"
                                value={filters.type}
                                options={(Object.keys(TYPES) as RecordType[]).map((t) => ({ value: t, label: TYPES[t].label }))}
                                onChange={(v) => setFilter('type', v)}
                            />
                            <NativeSelect
                                label="Deleted and restored"
                                value={filters.status}
                                options={[
                                    { value: 'deleted', label: 'Still deleted' },
                                    { value: 'restored', label: 'Restored' },
                                ]}
                                onChange={(v) => setFilter('status', v)}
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
                                            <th className="py-2 pr-4 font-medium">Item</th>
                                            <th className="py-2 pr-4 font-medium">Type</th>
                                            <th className="py-2 pr-4 font-medium">Deleted</th>
                                            <th className="py-2 pr-4 font-medium">Deleted by</th>
                                            <th className="py-2 pr-4 font-medium">Status</th>
                                            <th className="py-2 text-right font-medium">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.records.data.map((r) => {
                                            const { label, icon: Icon } = TYPES[r.type];
                                            return (
                                                <tr key={r.id}>
                                                    <td className="py-3 pr-4 font-medium">{r.label}</td>
                                                    <td className="py-3 pr-4">
                                                        <span className="text-muted-foreground inline-flex items-center gap-1.5">
                                                            <Icon className="size-4" /> {label}
                                                        </span>
                                                    </td>
                                                    <td className="py-3 pr-4 whitespace-nowrap">{formatDate(r.deleted_at, true)}</td>
                                                    <td className="py-3 pr-4">{r.deleted_by?.name ?? '—'}</td>
                                                    <td className="py-3 pr-4">
                                                        {r.restored_at ? (
                                                            <span
                                                                className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400"
                                                                title={`Restored ${formatDate(r.restored_at, true)}${r.restored_by ? ` by ${r.restored_by.name}` : ''}`}
                                                            >
                                                                <CheckCircle2 className="size-4" /> Restored
                                                            </span>
                                                        ) : (
                                                            <span className="inline-flex items-center gap-1 text-red-700 dark:text-red-400">
                                                                <Trash2 className="size-4" /> Deleted
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="py-3 text-right">
                                                        {r.can_restore ? (
                                                            <Button
                                                                size="sm"
                                                                variant="outline"
                                                                className="w-28"
                                                                disabled={pending}
                                                                onClick={() => restore(r)}
                                                            >
                                                                <RotateCcw className="size-4" /> Restore
                                                            </Button>
                                                        ) : (
                                                            <span className="text-muted-foreground inline-flex w-28 justify-center text-xs">
                                                                {r.restored_by ? `by ${r.restored_by.name}` : 'Restored'}
                                                            </span>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                        {data.records.data.length === 0 && (
                                            <tr>
                                                <td colSpan={6} className="text-muted-foreground py-10 text-center">
                                                    Nothing here. Deleted accounts, proposals and colleges/offices will appear in this list.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.records} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}

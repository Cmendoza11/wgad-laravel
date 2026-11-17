import { FilterBar, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { RatingBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { useUser } from '@/contexts/auth';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api, errorMessage } from '@/lib/api';
import { formatDate, formatScore, MAX_TOTAL } from '@/lib/gad';
import { type Paginated, type Proposal } from '@/types';
import { LoaderCircle, RotateCcw, Trash2 } from 'lucide-react';
import { useState } from 'react';

type DeletedProposal = Proposal & { deleted_at: string };

/**
 * The scorer's "Recently deleted": proposals they deleted, restorable exactly as they were.
 */
export default function RecentlyDeleted() {
    const user = useUser();
    const flash = useFlash();
    const confirm = useConfirm();
    const { filters, query, setFilter, setPage } = useFilters<{ search?: string; page?: string }>();
    const { data, error, reload } = useApi<{ proposals: Paginated<DeletedProposal> }>(`/scoring/deleted${query ? `?${query}` : ''}`);
    const [restoring, setRestoring] = useState<number | null>(null);

    const restore = async (p: DeletedProposal) => {
        const ok = await confirm({
            title: `Restore "${p.title}"?`,
            description: 'It goes back to your lists with its scores, exactly as it was before it was deleted.',
            confirmLabel: 'Restore',
        });
        if (!ok) return;
        setRestoring(p.id);
        try {
            const res = await api.post<{ message: string }>(`/scoring/deleted/${p.id}/restore`);
            flash.success(res.data.message);
            await reload({ silent: true });
        } catch (e) {
            flash.error(errorMessage(e));
        } finally {
            setRestoring(null);
        }
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Recently deleted', href: '/scoring/deleted' }]}>
            <Head title="Recently deleted" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title={`Recently deleted${data ? ` (${data.proposals.total})` : ''}`}
                    description="Proposals you deleted, with their scores, AI results and files. Restore one to put it back where it was."
                />

                <FilterBar>
                    <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search title or proponent" />
                </FilterBar>

                {!data ? (
                    <PageState error={error} onRetry={() => reload()} />
                ) : data.proposals.data.length === 0 ? (
                    <div className="text-muted-foreground flex flex-col items-center gap-3 rounded-xl border border-dashed py-16 text-center text-sm">
                        <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                            <Trash2 className="size-6" />
                        </span>
                        <span>
                            <span className="text-foreground block font-medium">
                                {filters.search ? 'No deleted proposal matches' : 'Nothing here'}
                            </span>
                            {filters.search ? 'Try another search.' : 'Proposals you delete from To score or Scored proposals show up here.'}
                        </span>
                    </div>
                ) : (
                    <>
                        <ul className="grid gap-3">
                            {data.proposals.data.map((p) => (
                                <li key={p.id} className="bg-card flex flex-wrap items-center gap-x-6 gap-y-3 rounded-xl border p-4">
                                    <div className="min-w-0 flex-1">
                                        <p className="font-medium break-words">{p.title}</p>
                                        <p className="text-muted-foreground mt-0.5 text-xs">
                                            From {p.sender?.name}
                                            {p.office && <span title={p.office.name}> ({p.office.code})</span>} · revision {p.revision} · deleted{' '}
                                            {formatDate(p.deleted_at, true)}
                                            {user.role === 'admin' && p.scorer && ` · ${p.scorer.name}`}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <StatusBadge status={p.status} />
                                        {p.status === 'finished' && (
                                            <>
                                                <span className="text-sm tabular-nums">
                                                    {formatScore(p.total_score)} / {MAX_TOTAL}
                                                </span>
                                                <RatingBadge rating={p.rating} />
                                            </>
                                        )}
                                    </div>
                                    <Button variant="outline" size="sm" onClick={() => restore(p)} disabled={restoring !== null}>
                                        {restoring === p.id ? <LoaderCircle className="size-4 animate-spin" /> : <RotateCcw className="size-4" />}{' '}
                                        Restore
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        <Pagination page={data.proposals} onPage={setPage} />
                    </>
                )}
            </div>
        </AppLayout>
    );
}

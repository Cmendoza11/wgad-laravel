import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { ProposalProgress } from '@/components/proposal-progress';
import { RescoreDialog, type RescoreTarget } from '@/components/rescore-dialog';
import { RatingBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useConfirm } from '@/contexts/confirm';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api, apiUrl } from '@/lib/api';
import { formatDate, formatPeso, formatScore, MAX_TOTAL, statusLabels } from '@/lib/gad';
import { type Office, type Paginated, type Proposal, type ScorerOption } from '@/types';
import { FileSpreadsheet, MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { Link } from 'react-router';

interface ProposalsData {
    proposals: Paginated<Proposal>;
    scorers: ScorerOption[];
    offices: Office[];
}

type Filters = { search?: string; status?: string; office_id?: string; page?: string };

export default function AdminProposals() {
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<ProposalsData>(`/admin/proposals${query ? `?${query}` : ''}`);
    const { run, pending } = useAction();
    const confirm = useConfirm();
    const refresh = () => reload({ silent: true });
    const [reopening, setReopening] = useState<RescoreTarget | null>(null);

    const assign = async (p: Proposal, scorerId: string) => {
        if (!scorerId) return;
        const scorer = data?.scorers.find((s) => s.id === Number(scorerId));
        const ok = await confirm({
            title: `Assign "${p.title}" to ${scorer?.name ?? 'this scorer'}?`,
            description: p.scorer
                ? `It moves from ${p.scorer.name} to ${scorer?.name ?? 'the new scorer'}, who is notified. Saved scores are kept.`
                : 'The scorer is notified and can start grading it.',
            confirmLabel: 'Assign',
        });
        if (!ok) return;
        run(() => api.patch(`/admin/proposals/${p.id}/assign`, { scorer_id: Number(scorerId) }), refresh);
    };

    const setStatus = async (p: Proposal, status: 'pending', message: string) => {
        const ok = await confirm({ title: 'Unassign the scorer?', description: message, confirmLabel: 'Unassign', tone: 'destructive' });
        if (!ok) return;
        run(() => api.patch(`/admin/proposals/${p.id}/status`, { status }), refresh);
    };

    const archive = async (p: Proposal) => {
        const ok = await confirm({
            title: `Archive "${p.title}"?`,
            description: 'It is hidden from every list and moved to the Recycle Bin, where it can be restored.',
            confirmLabel: 'Archive',
            tone: 'destructive',
        });
        if (!ok) return;
        run(() => api.delete(`/admin/proposals/${p.id}`), refresh);
    };

    const exportQuery = new URLSearchParams(Object.entries(filters).filter(([k, v]) => k !== 'page' && v) as [string, string][]).toString();

    return (
        <AppLayout breadcrumbs={[{ title: 'Proposals', href: '/admin/proposals' }]}>
            <Head title="Proposals" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title="Proposals"
                    description="Assign a GAD scorer to each new proposal. Assigning moves it to “Now Grading” and notifies the scorer."
                    actions={
                        <Button variant="outline" asChild>
                            <a href={apiUrl(`/admin/proposals/export${exportQuery ? `?${exportQuery}` : ''}`)}>
                                <FileSpreadsheet className="size-4" /> Export CSV
                            </a>
                        </Button>
                    }
                />
                <Card data-tour="admin-proposals" className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search title or proponent" />
                            <NativeSelect
                                label="All statuses"
                                value={filters.status}
                                options={Object.entries(statusLabels).map(([value, label]) => ({ value, label }))}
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
                            {data.scorers.length === 0 && (
                                <p className="mx-5 mt-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                    There are no active GAD scorers yet. Approve a scorer account under Users first.
                                </p>
                            )}

                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead className="text-muted-foreground border-b text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-4 font-medium">Proposal</th>
                                            <th className="py-2 pr-4 font-medium">Status and progress</th>
                                            <th className="py-2 pr-4 font-medium">Scorer</th>
                                            <th className="py-2 pr-4 text-right font-medium">Score</th>
                                            <th className="py-2 pr-4 font-medium">Rating</th>
                                            <th className="py-2 font-medium">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.proposals.data.map((p) => (
                                            <tr key={p.id} className="align-top">
                                                <td className="py-3 pr-4">
                                                    <a
                                                        href={apiUrl(`/proposals/${p.id}/file`)}
                                                        target="_blank"
                                                        rel="noopener"
                                                        className="font-medium hover:underline"
                                                    >
                                                        {p.title}
                                                    </a>
                                                    <p className="text-muted-foreground text-xs">
                                                        {p.sender?.name}
                                                        {p.office && <span title={p.office.name}> · {p.office.code}</span>} ·{' '}
                                                        {formatDate(p.submitted_at ?? p.created_at)}
                                                        {p.budget !== null && <> · {formatPeso(p.budget)}</>}
                                                    </p>
                                                    {p.revision > 1 && (
                                                        <p className="text-muted-foreground mt-0.5 text-xs">
                                                            <span className="bg-secondary text-foreground rounded px-1.5 py-0.5 font-semibold">
                                                                Revision {p.revision}
                                                            </span>
                                                            {p.latest_revision?.scorer && <> · last scored by {p.latest_revision.scorer.name}</>}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-4">
                                                    <StatusBadge status={p.status} />
                                                    {p.progress && <ProposalProgress steps={p.progress} compact className="mt-2" />}
                                                </td>
                                                <td className="py-3 pr-4">
                                                    {p.status === 'finished' ? (
                                                        (p.scorer?.name ?? '—')
                                                    ) : (
                                                        <select
                                                            aria-label={`Scorer for ${p.title}`}
                                                            value={p.scorer?.id ?? ''}
                                                            onChange={(e) => assign(p, e.target.value)}
                                                            disabled={data.scorers.length === 0 || pending}
                                                            className="native-select h-8 max-w-56"
                                                        >
                                                            <option value="">Assign scorer…</option>
                                                            {data.scorers.map((s) => (
                                                                <option key={s.id} value={s.id}>
                                                                    {s.name} · {s.grading_count} grading
                                                                </option>
                                                            ))}
                                                        </select>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-4 text-right whitespace-nowrap tabular-nums">
                                                    {p.total_score !== null ? `${formatScore(p.total_score)} / ${MAX_TOTAL}` : '—'}
                                                </td>
                                                <td className="py-3 pr-4">
                                                    <RatingBadge rating={p.rating} />
                                                </td>
                                                <td className="py-3 text-right">
                                                    <DropdownMenu>
                                                        <DropdownMenuTrigger asChild>
                                                            <Button variant="ghost" size="icon" aria-label={`Actions for ${p.title}`}>
                                                                <MoreHorizontal className="size-4" />
                                                            </Button>
                                                        </DropdownMenuTrigger>
                                                        <DropdownMenuContent align="end">
                                                            <DropdownMenuItem asChild>
                                                                <a href={apiUrl(`/proposals/${p.id}/file`)} target="_blank" rel="noopener">
                                                                    Open document
                                                                </a>
                                                            </DropdownMenuItem>
                                                            {p.status !== 'pending' && (
                                                                <DropdownMenuItem asChild>
                                                                    <Link to={`/proposals/${p.id}/results`}>View scores</Link>
                                                                </DropdownMenuItem>
                                                            )}
                                                            {p.has_graded_excel && (
                                                                <DropdownMenuItem asChild>
                                                                    <a href={apiUrl(`/proposals/${p.id}/graded`)}>Download GAD Score Form</a>
                                                                </DropdownMenuItem>
                                                            )}
                                                            {p.has_reviewed_document && (
                                                                <DropdownMenuItem asChild>
                                                                    <a href={apiUrl(`/proposals/${p.id}/reviewed`)}>
                                                                        Download proposal with GAD comment
                                                                    </a>
                                                                </DropdownMenuItem>
                                                            )}
                                                            {p.status === 'finished' && (
                                                                <DropdownMenuItem
                                                                    onSelect={() =>
                                                                        setReopening({ id: p.id, title: p.title, total_score: p.total_score ?? null })
                                                                    }
                                                                >
                                                                    Reopen for scoring
                                                                </DropdownMenuItem>
                                                            )}
                                                            {p.status === 'now_grading' && (
                                                                <DropdownMenuItem
                                                                    onSelect={() =>
                                                                        setStatus(
                                                                            p,
                                                                            'pending',
                                                                            `Unassign the scorer from "${p.title}"? Saved scores are kept.`,
                                                                        )
                                                                    }
                                                                >
                                                                    Unassign scorer
                                                                </DropdownMenuItem>
                                                            )}
                                                            <DropdownMenuSeparator />
                                                            <DropdownMenuItem className="text-red-600 focus:text-red-600" onSelect={() => archive(p)}>
                                                                Archive
                                                            </DropdownMenuItem>
                                                        </DropdownMenuContent>
                                                    </DropdownMenu>
                                                </td>
                                            </tr>
                                        ))}
                                        {data.proposals.data.length === 0 && (
                                            <tr>
                                                <td colSpan={6} className="text-muted-foreground py-8 text-center">
                                                    No proposals match these filters.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.proposals} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>
            </div>
            <RescoreDialog
                proposal={reopening}
                onClose={() => setReopening(null)}
                onReopened={() => {
                    setReopening(null);
                    refresh();
                }}
                send={(id, reason) => api.patch<{ message: string }>(`/admin/proposals/${id}/status`, { status: 'now_grading', reason })}
            />
        </AppLayout>
    );
}

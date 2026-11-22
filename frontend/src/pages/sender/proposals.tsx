import { SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { ProposalProgress } from '@/components/proposal-progress';
import { ProposalItem, ReviseDialog } from '@/components/sender-proposal';
import { RatingBadge, StageBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useConfirm } from '@/contexts/confirm';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate, formatScore, MAX_TOTAL } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Paginated, type Proposal } from '@/types';
import { Eye, FileUp, Inbox } from 'lucide-react';
import { useState } from 'react';
import { Link } from 'react-router';

interface ListData {
    proposals: Paginated<Proposal>;
    stats: { total: number; pending: number; now_grading: number; finished: number; rejected: number };
    maxUploadKb: number;
}

type Filters = { status?: string; search?: string; page?: string };

const TABS: { value: string; label: string; count: (s: ListData['stats']) => number }[] = [
    { value: '', label: 'All', count: (s) => s.total },
    { value: 'pending', label: 'Pending', count: (s) => s.pending },
    { value: 'now_grading', label: 'Being scored', count: (s) => s.now_grading },
    { value: 'finished', label: 'Finished', count: (s) => s.finished },
    { value: 'rejected', label: 'Not accepted', count: (s) => s.rejected },
];

/**
 * Proponent → Submitted Proposals: every proposal they sent, ten to a page, by status and title. Each one opens in a
 * window with its progress, results, files and actions (withdraw, submit a revision).
 */
export default function SubmittedProposals() {
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<ListData>(`/sender/proposals/all${query ? `?${query}` : ''}`);
    const [openId, setOpenId] = useState<number | null>(null);
    const [revising, setRevising] = useState<Proposal | null>(null);
    const { run, pending } = useAction();
    const confirm = useConfirm();

    // The open proposal comes from the current page's data, so it stays up to date after an action.
    const open = data?.proposals.data.find((p) => p.id === openId) ?? null;
    const refresh = () => reload({ silent: true });

    const withdraw = async (p: Proposal) => {
        const ok = await confirm({
            title: `Withdraw "${p.title}"?`,
            description: "It is removed from the GAD office's queue. You can submit it again later as a new proposal.",
            confirmLabel: 'Withdraw',
            tone: 'destructive',
        });
        if (!ok) return;
        run(
            () => api.delete(`/sender/proposals/${p.id}`),
            () => {
                setOpenId(null);
                refresh();
            },
        );
    };

    const status = filters.status ?? '';

    return (
        <AppLayout breadcrumbs={[{ title: 'Submitted Proposals', href: '/sender/proposals' }]}>
            <Head title="Submitted Proposals" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Proponent"
                    title="Submitted proposals"
                    description="Every proposal you sent to the GAD office. Open one to see its progress, results and files."
                    actions={
                        <Button asChild>
                            <Link to="/sender">
                                <FileUp className="size-4" /> Submit a proposal
                            </Link>
                        </Button>
                    }
                />

                <Card className="gap-0 overflow-hidden py-0">
                    <div className="bg-muted/30 flex flex-col gap-3 border-b px-4 py-3 sm:px-5 lg:flex-row lg:items-center lg:justify-between">
                        <div role="tablist" aria-label="Filter by status" className="-mx-1 flex gap-1 overflow-x-auto px-1 pb-1 lg:pb-0">
                            {TABS.map((tab) => {
                                const selected = status === tab.value;
                                return (
                                    <button
                                        key={tab.value || 'all'}
                                        type="button"
                                        role="tab"
                                        aria-selected={selected}
                                        onClick={() => setFilter('status', tab.value)}
                                        className={cn(
                                            'inline-flex shrink-0 items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium transition-colors',
                                            selected
                                                ? 'bg-primary text-primary-foreground shadow-sm'
                                                : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                        )}
                                    >
                                        {tab.label}
                                        {data && (
                                            <span
                                                className={cn(
                                                    'rounded-full px-1.5 text-xs tabular-nums',
                                                    selected ? 'bg-primary-foreground/20' : 'bg-muted-foreground/10',
                                                )}
                                            >
                                                {tab.count(data.stats)}
                                            </span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                        <div className="lg:w-72">
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search by title" />
                        </div>
                    </div>

                    {!data ? (
                        <PageState error={error} onRetry={() => reload()} />
                    ) : data.proposals.data.length === 0 ? (
                        <div className="text-muted-foreground flex flex-col items-center gap-3 px-6 py-16 text-center text-sm">
                            <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                                <Inbox className="size-6" />
                            </span>
                            <span>
                                <span className="text-foreground block font-medium">
                                    {data.stats.total === 0 ? 'No proposals yet' : 'No proposals match these filters'}
                                </span>
                                {data.stats.total === 0 ? 'Submit your first proposal from My Proposals.' : 'Try another status or search.'}
                            </span>
                        </div>
                    ) : (
                        <>
                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead className="text-muted-foreground border-b text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-4 pl-5 font-medium">Proposal</th>
                                            <th className="py-2 pr-4 font-medium">Submitted</th>
                                            <th className="py-2 pr-4 font-medium">Status and progress</th>
                                            <th className="py-2 pr-4 font-medium">Result</th>
                                            <th className="py-2 pr-5 text-right font-medium">
                                                <span className="sr-only">Actions</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.proposals.data.map((p) => (
                                            <tr key={p.id} className="hover:bg-muted/30 align-top transition-colors">
                                                <td className="py-3 pr-4 pl-5">
                                                    <button
                                                        type="button"
                                                        onClick={() => setOpenId(p.id)}
                                                        className="text-left font-medium break-words underline-offset-4 hover:underline"
                                                    >
                                                        {p.title}
                                                    </button>
                                                    <p className="text-muted-foreground mt-0.5 text-xs">
                                                        {p.office?.code ?? '—'}
                                                        {p.revision > 1 && ` · Revision ${p.revision}`}
                                                    </p>
                                                </td>
                                                <td className="py-3 pr-4 whitespace-nowrap tabular-nums">
                                                    {formatDate(p.submitted_at ?? p.created_at)}
                                                </td>
                                                <td className="py-3 pr-4">
                                                    {/* One block, so the phone card layout keeps the badge and its progress together. */}
                                                    <div className="flex min-w-0 flex-col items-start gap-2">
                                                        {p.stage ? <StageBadge stage={p.stage} /> : <StatusBadge status={p.status} />}
                                                        {p.progress && <ProposalProgress steps={p.progress} compact className="w-full max-w-56" />}
                                                    </div>
                                                </td>
                                                <td className="py-3 pr-4">
                                                    {p.status === 'finished' ? (
                                                        <div className="flex flex-col items-start gap-1">
                                                            <span className="font-semibold tabular-nums">
                                                                {formatScore(p.total_score)}
                                                                <span className="text-muted-foreground font-normal"> / {MAX_TOTAL}</span>
                                                            </span>
                                                            <RatingBadge rating={p.rating} />
                                                        </div>
                                                    ) : (
                                                        <span className="text-muted-foreground">—</span>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-5 text-right">
                                                    <Button size="sm" variant="outline" onClick={() => setOpenId(p.id)}>
                                                        <Eye className="size-4" /> View
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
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

            <Dialog open={open !== null} onOpenChange={(isOpen) => !isOpen && setOpenId(null)}>
                <DialogContent className="max-h-[90vh] grid-cols-[minmax(0,1fr)] overflow-y-auto sm:max-w-3xl">
                    {open && (
                        <>
                            <DialogHeader>
                                <DialogTitle className="sr-only">{open.title}</DialogTitle>
                                <DialogDescription className="sr-only">Progress, results and files of this proposal.</DialogDescription>
                            </DialogHeader>
                            {/* Room on the right of the first row for the window's close button. */}
                            <ul className="-my-4 [&>li>div:first-of-type]:pr-8">
                                <ProposalItem
                                    proposal={open}
                                    busy={pending}
                                    onWithdraw={() => withdraw(open)}
                                    onRevise={() => {
                                        setOpenId(null);
                                        setRevising(open);
                                    }}
                                />
                            </ul>
                        </>
                    )}
                </DialogContent>
            </Dialog>

            <ReviseDialog
                proposal={revising}
                maxUploadKb={data?.maxUploadKb ?? 10240}
                onClose={() => setRevising(null)}
                onSubmitted={() => {
                    setRevising(null);
                    refresh();
                }}
            />
        </AppLayout>
    );
}

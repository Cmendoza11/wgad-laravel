import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { StatCard } from '@/components/stat-card';
import { RatingBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useUser } from '@/contexts/auth';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatScore, MAX_TOTAL } from '@/lib/gad';
import { type Proposal } from '@/types';
import { CheckCircle2, ClipboardCheck, Gauge, Inbox } from 'lucide-react';
import { Link } from 'react-router';

interface ScoringInbox {
    proposals: Proposal[];
    leafCount: number;
}

export default function ScoringIndex() {
    const user = useUser();
    const { data, error, reload } = useApi<ScoringInbox>('/scoring');

    return (
        <AppLayout breadcrumbs={[{ title: 'Scoring', href: '/scoring' }]}>
            <Head title="Scoring" />
            {!data ? <PageState error={error} onRetry={() => reload()} /> : <ScoringLists {...data} isAdmin={user.role === 'admin'} />}
        </AppLayout>
    );
}

function ScoringLists({ proposals, leafCount, isAdmin }: ScoringInbox & { isAdmin: boolean }) {
    const active = proposals.filter((p) => p.status === 'now_grading');
    const done = proposals.filter((p) => p.status === 'finished');
    const scoredDone = done.filter((p) => p.total_score !== null);
    const average = scoredDone.length ? scoredDone.reduce((sum, p) => sum + (p.total_score ?? 0), 0) / scoredDone.length : null;

    return (
        <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
            <PageHeader
                eyebrow="Evaluation"
                title={isAdmin ? 'Scoring' : 'My proposals'}
                description={
                    isAdmin
                        ? 'Every proposal being graded and those already returned.'
                        : 'Proposals assigned to you by the GAD office. Accept or override each AI suggestion; scores save automatically.'
                }
            />

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <StatCard label="To score" value={active.length} icon={ClipboardCheck} tone="blue" hint="Now grading" />
                <StatCard label="Returned" value={done.length} icon={CheckCircle2} tone="emerald" hint="Sent back to proponents" />
                <StatCard label="Average score" value={formatScore(average)} icon={Gauge} tone="violet" hint="Of returned proposals, out of 20" />
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>To score ({active.length})</CardTitle>
                    <CardDescription>
                        {isAdmin
                            ? 'All proposals currently being graded.'
                            : 'Proposals the administrator has assigned to you. Scores save automatically as you go.'}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {active.length === 0 ? (
                        <div className="text-muted-foreground flex flex-col items-center gap-3 rounded-lg border border-dashed py-12 text-center text-sm">
                            <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                                <Inbox className="size-6" />
                            </span>
                            <span>
                                <span className="text-foreground block font-medium">You're all caught up</span>
                                Nothing to score right now.
                            </span>
                        </div>
                    ) : (
                        <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {active.map((p) => {
                                const scored = p.scored_items ?? 0;
                                const pct = leafCount ? Math.round((scored / leafCount) * 100) : 0;
                                return (
                                    <li
                                        key={p.id}
                                        className="hover:border-primary/40 bg-background flex flex-col gap-3 rounded-xl border p-4 shadow-xs transition-[border-color,box-shadow] hover:shadow-md"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <p className="font-medium break-words">{p.title}</p>
                                            <StatusBadge status={p.status} />
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            From {p.sender?.name}
                                            {p.office && <span title={p.office.name}> ({p.office.code})</span>} · assigned {formatDate(p.assigned_at)}
                                            {p.revision > 1 && ` · revision ${p.revision}`}
                                            {isAdmin && p.scorer && ` · ${p.scorer.name}`}
                                        </p>
                                        <div>
                                            <div className="text-muted-foreground mb-1 flex justify-between text-xs">
                                                <span>Progress</span>
                                                <span className="tabular-nums">
                                                    {scored} / {leafCount} items
                                                </span>
                                            </div>
                                            <div className="bg-muted h-2 overflow-hidden rounded-full">
                                                <div
                                                    className="h-full rounded-full bg-gradient-to-r from-violet-500 to-indigo-500 transition-[width]"
                                                    style={{ width: `${pct}%` }}
                                                />
                                            </div>
                                        </div>
                                        <Button asChild className="mt-auto">
                                            <Link to={`/scoring/${p.id}`}>{scored > 0 ? 'Continue scoring' : 'Start scoring'}</Link>
                                        </Button>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </CardContent>
            </Card>

            <Card className="overflow-hidden">
                <CardHeader>
                    <CardTitle>Returned ({done.length})</CardTitle>
                    <CardDescription>Proposals already scored and sent back to their proponents.</CardDescription>
                </CardHeader>
                <div className="overflow-x-auto border-t">
                    {done.length === 0 ? (
                        <p className="text-muted-foreground py-8 text-center text-sm">None yet.</p>
                    ) : (
                        <table className="data-table">
                            <thead className="text-muted-foreground border-b text-left text-xs">
                                <tr>
                                    <th className="py-2 pr-4 font-medium">Proposal</th>
                                    <th className="py-2 pr-4 font-medium">Proponent</th>
                                    <th className="py-2 pr-4 text-right font-medium">Score</th>
                                    <th className="py-2 pr-4 font-medium">Rating</th>
                                    <th className="py-2 font-medium">Returned</th>
                                    <th className="py-2 font-medium">
                                        <span className="sr-only">Results</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {done.map((p) => (
                                    <tr key={p.id}>
                                        <td className="py-3 pr-4">
                                            <Link to={`/scoring/${p.id}`} className="font-medium hover:underline">
                                                {p.title}
                                            </Link>
                                        </td>
                                        <td className="py-3 pr-4">{p.sender?.name}</td>
                                        <td className="py-3 pr-4 text-right tabular-nums">
                                            {formatScore(p.total_score)} / {MAX_TOTAL}
                                        </td>
                                        <td className="py-3 pr-4">
                                            <RatingBadge rating={p.rating} />
                                        </td>
                                        <td className="py-3 whitespace-nowrap">{formatDate(p.returned_at)}</td>
                                        <td className="py-3 text-right">
                                            <Link
                                                to={`/proposals/${p.id}/results`}
                                                className="text-primary text-xs font-medium whitespace-nowrap hover:underline"
                                            >
                                                Results
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </Card>
        </div>
    );
}

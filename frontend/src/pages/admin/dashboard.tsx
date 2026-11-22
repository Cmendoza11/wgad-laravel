import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { StatCard, type StatTone } from '@/components/stat-card';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { formatDate, formatPeso, formatScore } from '@/lib/gad';
import { type AuditLog } from '@/types';
import {
    ArrowRight,
    Banknote,
    Bug,
    CheckCircle2,
    Clock,
    Gauge,
    Hourglass,
    LoaderCircle,
    type LucideIcon,
    PiggyBank,
    Printer,
    UserCheck,
} from 'lucide-react';
import { Link } from 'react-router';

export interface OfficeFigures {
    office_id: number | null;
    name: string;
    code: string | null;
    total: number;
    finished: number;
    average_score: number | null;
    budget: number;
    gad_budget: number;
}

export interface DashboardStats {
    kpis: {
        users: number;
        pendingUsers: number;
        proposals: number;
        pending: number;
        grading: number;
        finished: number;
        averageScore: number | null;
        /** Budgets of returned proposals, and the part of them attributable to GAD (HGDG). */
        totalBudget: number;
        gadBudget: number;
        averageTurnaroundDays: number | null;
    };
    ratings: { value: string; label: string; count: number }[];
    workload: { id: number; name: string; email: string; in_progress: number; finished: number; average_score: number | null }[];
    offices: OfficeFigures[];
}

/**
 * Proposals, results and GAD-attributable budget per college / office.
 */
export function OfficeBreakdown({ offices, compact = false }: { offices: OfficeFigures[]; compact?: boolean }) {
    if (offices.length === 0) return <p className="text-muted-foreground text-sm">No proposals yet.</p>;

    const cell = compact ? 'py-1 pr-2' : 'py-2.5 pr-3';
    const totals = offices.reduce((t, o) => ({ budget: t.budget + o.budget, gad: t.gad + o.gad_budget }), { budget: 0, gad: 0 });

    return (
        <table className={compact ? 'w-full text-sm' : 'data-table'}>
            <thead className="text-muted-foreground border-b text-left text-xs">
                <tr>
                    <th className={`${cell} font-medium`}>College / office</th>
                    <th className={`${cell} text-right font-medium`}>Proposals</th>
                    <th className={`${cell} text-right font-medium`}>Returned</th>
                    <th className={`${cell} text-right font-medium`}>Avg. score</th>
                    <th className={`${cell} text-right font-medium`}>Budget</th>
                    <th className={`${cell} text-right font-medium`}>GAD budget</th>
                </tr>
            </thead>
            <tbody className="divide-y">
                {offices.map((o) => (
                    <tr key={o.office_id ?? 'none'}>
                        <td className={cell}>
                            {o.code && <span className="font-medium">{o.code} </span>}
                            <span className={o.code ? 'text-muted-foreground' : ''}>{o.name}</span>
                        </td>
                        <td className={`${cell} text-right tabular-nums`}>{o.total}</td>
                        <td className={`${cell} text-right tabular-nums`}>{o.finished}</td>
                        <td className={`${cell} text-right tabular-nums`}>{formatScore(o.average_score)}</td>
                        <td className={`${cell} text-right whitespace-nowrap tabular-nums`}>{formatPeso(o.budget)}</td>
                        <td className={`${cell} text-right whitespace-nowrap tabular-nums`}>{formatPeso(o.gad_budget)}</td>
                    </tr>
                ))}
            </tbody>
            <tfoot className="border-t font-medium">
                <tr>
                    <td className={cell} colSpan={4}>
                        Total (returned proposals)
                    </td>
                    <td className={`${cell} text-right whitespace-nowrap tabular-nums`}>{formatPeso(totals.budget)}</td>
                    <td className={`${cell} text-right whitespace-nowrap tabular-nums`}>{formatPeso(totals.gad)}</td>
                </tr>
            </tfoot>
        </table>
    );
}

const ratingBarColors: Record<string, string> = {
    invisible: 'bg-rose-500',
    conditional_pass: 'bg-amber-500',
    gender_sensitive: 'bg-sky-500',
    gender_responsive: 'bg-emerald-500',
};

export function RatingDistribution({ ratings }: { ratings: DashboardStats['ratings'] }) {
    const max = Math.max(1, ...ratings.map((r) => r.count));
    const total = ratings.reduce((s, r) => s + r.count, 0);

    return (
        <div>
            <ul className="grid gap-3">
                {ratings.map((r) => (
                    <li key={r.value} className="grid grid-cols-[9.5rem_1fr_2.5rem] items-center gap-3 text-sm">
                        <span className="text-muted-foreground truncate">{r.label}</span>
                        <span className="bg-muted h-2.5 overflow-hidden rounded-full" title={`${r.label}: ${r.count} proposal(s)`}>
                            <span
                                className={`block h-full rounded-full transition-[width] duration-500 ${ratingBarColors[r.value] ?? 'bg-primary'}`}
                                style={{ width: `${(r.count / max) * 100}%` }}
                            />
                        </span>
                        <span className="text-right font-medium tabular-nums">{r.count}</span>
                    </li>
                ))}
            </ul>
            {total === 0 && <p className="text-muted-foreground mt-3 text-xs">No proposals have been scored yet.</p>}
        </div>
    );
}

type DashboardData = DashboardStats & { recentActivity: AuditLog[]; openErrors: number };

export default function AdminDashboard() {
    const { data, error, reload } = useApi<DashboardData>('/admin/dashboard');

    return (
        <AppLayout breadcrumbs={[{ title: 'Dashboard', href: '/admin' }]}>
            <Head title="Admin Dashboard" />
            {!data ? <PageState error={error} onRetry={() => reload()} /> : <Overview {...data} />}
        </AppLayout>
    );
}

function Overview({ kpis, ratings, workload, offices, recentActivity, openErrors }: DashboardData) {
    const tiles: { label: string; value: string | number; icon: LucideIcon; tone: StatTone; href: string | null; hint: string }[] = [
        {
            label: 'Awaiting assignment',
            value: kpis.pending,
            icon: Clock,
            tone: 'amber',
            href: '/admin/proposals?status=pending',
            hint: 'Needs a scorer',
        },
        {
            label: 'Now grading',
            value: kpis.grading,
            icon: LoaderCircle,
            tone: 'blue',
            href: '/admin/proposals?status=now_grading',
            hint: 'With GAD scorers',
        },
        {
            label: 'Finished',
            value: kpis.finished,
            icon: CheckCircle2,
            tone: 'emerald',
            href: '/admin/proposals?status=finished',
            hint: 'Returned to proponents',
        },
        { label: 'Average score', value: formatScore(kpis.averageScore), icon: Gauge, tone: 'violet', href: null, hint: 'Out of 20 (HGDG)' },
        {
            label: 'Accounts pending approval',
            value: kpis.pendingUsers,
            icon: UserCheck,
            tone: 'rose',
            href: '/admin/users?status=pending',
            hint: 'Review registrations',
        },
        {
            label: 'Budget of returned proposals',
            value: formatPeso(kpis.totalBudget),
            icon: Banknote,
            tone: 'slate',
            href: null,
            hint: 'Proposed budgets',
        },
        {
            label: 'GAD-attributable budget',
            value: formatPeso(kpis.gadBudget),
            icon: PiggyBank,
            tone: 'emerald',
            href: null,
            hint: 'Budget × HGDG attribution',
        },
        {
            label: 'Average turnaround',
            value: kpis.averageTurnaroundDays === null ? '—' : `${kpis.averageTurnaroundDays} day${kpis.averageTurnaroundDays === 1 ? '' : 's'}`,
            icon: Hourglass,
            tone: 'sky',
            href: null,
            hint: 'Submission to return',
        },
    ];

    return (
        <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
            {openErrors > 0 && (
                <Link
                    to="/admin/error-logs"
                    className="flex items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 transition-colors hover:bg-red-100 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-300"
                >
                    <Bug className="size-4 shrink-0" />
                    <span className="flex-1">
                        {openErrors} open server error{openErrors === 1 ? '' : 's'} need{openErrors === 1 ? 's' : ''} a look.
                    </span>
                    <span className="inline-flex items-center gap-1 font-medium">
                        View error logs <ArrowRight className="size-4" />
                    </span>
                </Link>
            )}
            <PageHeader
                eyebrow="GAD Office"
                title="Dashboard"
                description={`${kpis.proposals} proposal${kpis.proposals === 1 ? '' : 's'} · ${kpis.users} account${kpis.users === 1 ? '' : 's'} · HGDG project design evaluation at a glance.`}
                actions={
                    <>
                        <Button variant="outline" asChild>
                            <Link to="/admin/report" target="_blank">
                                <Printer className="size-4" /> Printable report
                            </Link>
                        </Button>
                        <Button asChild>
                            <Link to="/admin/proposals">
                                Manage proposals <ArrowRight className="size-4" />
                            </Link>
                        </Button>
                    </>
                }
            />

            <div data-tour="admin-kpis" className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                {tiles.map((t) => (
                    <StatCard key={t.label} {...t} />
                ))}
            </div>

            <div className="grid gap-6 lg:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle>GAD rating of scored proposals</CardTitle>
                        <CardDescription>Number of finished proposals in each HGDG band</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <RatingDistribution ratings={ratings} />
                    </CardContent>
                </Card>

                <Card className="overflow-hidden">
                    <CardHeader>
                        <CardTitle>Scorer workload</CardTitle>
                        <CardDescription>Active GAD scorers</CardDescription>
                    </CardHeader>
                    <div className="overflow-x-auto border-t">
                        {workload.length === 0 ? (
                            <p className="text-muted-foreground p-6 text-sm">No active scorers.</p>
                        ) : (
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th className="py-2.5 pr-3">Scorer</th>
                                        <th className="py-2.5 pr-3 text-right">Grading</th>
                                        <th className="py-2.5 pr-3 text-right">Finished</th>
                                        <th className="py-2.5 text-right">Avg. score</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {workload.map((s) => (
                                        <tr key={s.id}>
                                            <td className="py-3 pr-3">
                                                <p className="font-medium">{s.name}</p>
                                                <p className="text-muted-foreground text-xs">{s.email}</p>
                                            </td>
                                            <td className="py-3 pr-3 text-right tabular-nums">{s.in_progress}</td>
                                            <td className="py-3 pr-3 text-right tabular-nums">{s.finished}</td>
                                            <td className="py-3 text-right tabular-nums">{formatScore(s.average_score)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </div>
                </Card>
            </div>

            <Card className="overflow-hidden">
                <CardHeader>
                    <CardTitle>By college / office</CardTitle>
                    <CardDescription>
                        GAD budget = budget × the HGDG attribution of the proposal's score (0%, 25%, 50%, 75% or 100%), for returned proposals.
                    </CardDescription>
                </CardHeader>
                <div className="overflow-x-auto border-t">
                    <OfficeBreakdown offices={offices} />
                </div>
            </Card>

            <Card>
                <CardHeader className="flex-row items-center justify-between space-y-0">
                    <div className="space-y-1">
                        <CardTitle>Recent activity</CardTitle>
                        <CardDescription>Latest entries in the audit trail</CardDescription>
                    </div>
                    <Button variant="ghost" size="sm" asChild>
                        <Link to="/admin/audit-logs">
                            View all <ArrowRight className="size-4" />
                        </Link>
                    </Button>
                </CardHeader>
                <CardContent>
                    <ul className="divide-y text-sm">
                        {recentActivity.map((log) => (
                            <li key={log.id} className="flex flex-wrap items-center gap-x-3 gap-y-1 py-2.5">
                                <span className="bg-primary/10 text-primary flex size-7 shrink-0 items-center justify-center rounded-full text-[11px] font-semibold">
                                    {(log.user?.name ?? 'System').charAt(0).toUpperCase()}
                                </span>
                                <span className="font-medium">{log.user?.name ?? 'System'}</span>
                                <code className="bg-muted text-muted-foreground rounded px-1.5 py-0.5 text-[11px]">{log.action}</code>
                                <span className="text-muted-foreground min-w-0 flex-1 truncate">{log.details}</span>
                                <span className="text-muted-foreground shrink-0 text-xs tabular-nums">{formatDate(log.created_at, true)}</span>
                            </li>
                        ))}
                        {recentActivity.length === 0 && <li className="text-muted-foreground py-2">No activity yet.</li>}
                    </ul>
                </CardContent>
            </Card>
        </div>
    );
}

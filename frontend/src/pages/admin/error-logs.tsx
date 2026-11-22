import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useConfirm } from '@/contexts/confirm';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { type AuditLog, type ErrorLog, type Paginated } from '@/types';
import { AlertTriangle, CheckCircle2, Copy, Eye, RotateCcw, ScrollText } from 'lucide-react';
import { useState } from 'react';
import { Link } from 'react-router';

interface ErrorLogsData {
    errors: Paginated<ErrorLog>;
    counts: { open: number; resolved: number; today: number };
}

interface ErrorDetail {
    error: ErrorLog & { trace: string | null };
    relatedActivity: AuditLog[];
}

type Filters = { status?: string; source?: string; search?: string; from?: string; to?: string; page?: string };

/** The short reference shown to users on an error (the start of the request ID). */
export const shortReference = (requestId: string | null) => (requestId ? requestId.slice(0, 8) : null);

/**
 * Admin → Error Logs: unhandled server errors and failed background jobs. The same error repeating is one row with a
 * count. Each one links to the audit entries written by the same request, so it can be traced to what the user did.
 */
export default function ErrorLogs() {
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<ErrorLogsData>(`/admin/error-logs${query ? `?${query}` : ''}`);
    const [openId, setOpenId] = useState<number | null>(null);

    return (
        <AppLayout breadcrumbs={[{ title: 'Error Logs', href: '/admin/error-logs' }]}>
            <Head title="Error Logs" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="System"
                    title="Error logs"
                    description={
                        <>
                            Server errors and failed background jobs, with where they happened and who was affected. Passwords, tokens and form data
                            are never saved here. Resolved errors are removed after 90 days.
                        </>
                    }
                />

                {data && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Counter label="Open" value={data.counts.open} tone={data.counts.open > 0 ? 'bad' : 'good'} />
                        <Counter label="Happened today" value={data.counts.today} />
                        <Counter label="Resolved" value={data.counts.resolved} />
                    </div>
                )}

                <Card className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput
                                value={filters.search}
                                onSearch={(v) => setFilter('search', v)}
                                placeholder="Search message, page or reference"
                            />
                            <NativeSelect
                                label="Open errors"
                                value={filters.status}
                                options={[
                                    { value: 'resolved', label: 'Resolved' },
                                    { value: 'all', label: 'All errors' },
                                ]}
                                onChange={(v) => setFilter('status', v)}
                            />
                            <NativeSelect
                                label="Web and background"
                                value={filters.source}
                                options={[
                                    { value: 'web', label: 'Web requests' },
                                    { value: 'background', label: 'Background jobs' },
                                ]}
                                onChange={(v) => setFilter('source', v)}
                            />
                            <label className="text-muted-foreground flex items-center gap-2 text-sm">
                                From
                                <Input type="date" className="w-40" value={filters.from ?? ''} onChange={(e) => setFilter('from', e.target.value)} />
                            </label>
                            <label className="text-muted-foreground flex items-center gap-2 text-sm">
                                To
                                <Input type="date" className="w-40" value={filters.to ?? ''} onChange={(e) => setFilter('to', e.target.value)} />
                            </label>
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
                                            <th className="py-2 pr-4 font-medium">Last seen</th>
                                            <th className="py-2 pr-4 font-medium">Error</th>
                                            <th className="py-2 pr-4 font-medium">Where</th>
                                            <th className="py-2 pr-4 text-right font-medium">Times</th>
                                            <th className="py-2 pr-4 font-medium">User</th>
                                            <th className="py-2 pr-4 font-medium">Status</th>
                                            <th className="py-2 text-right font-medium">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.errors.data.map((e) => (
                                            <tr key={e.id} className="align-top">
                                                <td className="py-3 pr-4 whitespace-nowrap tabular-nums">{formatDate(e.last_seen_at, true)}</td>
                                                <td className="max-w-md py-3 pr-4">
                                                    <p className="font-medium">{shortClass(e.exception)}</p>
                                                    <p className="text-muted-foreground line-clamp-2 text-xs break-words">{e.message}</p>
                                                </td>
                                                <td className="py-3 pr-4 text-xs">
                                                    {e.source === 'web' ? (
                                                        <>
                                                            <code className="bg-muted rounded px-1.5 py-0.5">{e.method}</code>{' '}
                                                            <span className="break-all">{e.route ?? e.url}</span>
                                                        </>
                                                    ) : (
                                                        <span className="text-muted-foreground">Background job</span>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-4 text-right tabular-nums">{e.occurrences}</td>
                                                <td className="py-3 pr-4">{e.user?.name ?? <span className="text-muted-foreground">—</span>}</td>
                                                <td className="py-3 pr-4">
                                                    <StatusLabel error={e} />
                                                </td>
                                                <td className="py-3 text-right">
                                                    <Button size="sm" variant="outline" onClick={() => setOpenId(e.id)}>
                                                        <Eye className="size-4" /> View
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                        {data.errors.data.length === 0 && (
                                            <tr>
                                                <td colSpan={7} className="text-muted-foreground py-8 text-center">
                                                    {(filters.status ?? 'open') === 'open'
                                                        ? 'No open errors. Everything is running fine.'
                                                        : 'No errors match these filters.'}
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.errors} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>
            </div>

            {openId !== null && <ErrorDialog id={openId} onClose={() => setOpenId(null)} onChanged={() => reload({ silent: true })} />}
        </AppLayout>
    );
}

function Counter({ label, value, tone }: { label: string; value: number; tone?: 'good' | 'bad' }) {
    const color = tone === 'bad' ? 'text-red-700 dark:text-red-400' : tone === 'good' ? 'text-emerald-700 dark:text-emerald-400' : '';
    return (
        <Card className="px-5 py-4">
            <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{label}</p>
            <p className={`mt-1 text-2xl font-semibold tabular-nums ${color}`}>{value}</p>
        </Card>
    );
}

function StatusLabel({ error }: { error: ErrorLog }) {
    return error.resolved_at ? (
        <span
            className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400"
            title={`Resolved ${formatDate(error.resolved_at, true)}${error.resolver ? ` by ${error.resolver.name}` : ''}`}
        >
            <CheckCircle2 className="size-4" /> Resolved
        </span>
    ) : (
        <span className="inline-flex items-center gap-1 text-red-700 dark:text-red-400">
            <AlertTriangle className="size-4" /> Open
        </span>
    );
}

const shortClass = (exception: string) => exception.split('\\').pop() ?? exception;

function ErrorDialog({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged: () => void }) {
    const { data, error, reload } = useApi<ErrorDetail>(`/admin/error-logs/${id}`);
    const { run, pending } = useAction();
    const confirm = useConfirm();
    const [copied, setCopied] = useState(false);
    const e = data?.error;

    const toggle = async () => {
        if (!e) return;
        const resolving = !e.resolved_at;
        const ok = await confirm({
            title: resolving ? 'Mark this error as resolved?' : 'Reopen this error?',
            description: resolving
                ? 'Do this once the cause is fixed. If the same error happens again, it shows up as a new open error.'
                : 'It goes back to the open errors list.',
            confirmLabel: resolving ? 'Mark resolved' : 'Reopen',
        });
        if (!ok) return;
        run(
            () => api.post(`/admin/error-logs/${e.id}/${resolving ? 'resolve' : 'reopen'}`),
            () => {
                reload({ silent: true });
                onChanged();
            },
        );
    };

    const copyReference = async () => {
        if (!e?.request_id) return;
        try {
            await navigator.clipboard.writeText(e.request_id);
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        } catch {
            // Clipboard blocked: the ID is still visible to select by hand.
        }
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] grid-cols-[minmax(0,1fr)] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle className="break-words">{e ? shortClass(e.exception) : 'Error details'}</DialogTitle>
                    <DialogDescription>{e ? `Error #${e.id} · ${e.source === 'web' ? 'web request' : 'background job'}` : ' '}</DialogDescription>
                </DialogHeader>

                {!e ? (
                    <PageState error={error} onRetry={() => reload()} />
                ) : (
                    <div className="flex flex-col gap-5 text-sm">
                        <p className="bg-muted rounded-md p-3 break-words whitespace-pre-wrap">{e.message}</p>

                        <dl className="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-[auto_1fr]">
                            <Field label="Status">
                                <StatusLabel error={e} />
                                {e.resolved_at && (
                                    <span className="text-muted-foreground ml-2 text-xs">
                                        {formatDate(e.resolved_at, true)}
                                        {e.resolver && ` by ${e.resolver.name}`}
                                    </span>
                                )}
                            </Field>
                            <Field label="Happened">
                                {e.occurrences} time{e.occurrences === 1 ? '' : 's'} · first {formatDate(e.first_seen_at, true)} · last{' '}
                                {formatDate(e.last_seen_at, true)}
                            </Field>
                            {e.source === 'web' && (
                                <Field label="Request">
                                    <code className="bg-muted rounded px-1.5 py-0.5 text-xs">{e.method}</code>{' '}
                                    <span className="break-all">{e.url}</span>
                                    {e.route && <span className="text-muted-foreground block text-xs">Route: {e.route}</span>}
                                </Field>
                            )}
                            <Field label="User">
                                {e.user ? `${e.user.name} (${e.user.email})` : '—'}
                                {e.ip_address && <span className="text-muted-foreground block text-xs">IP {e.ip_address}</span>}
                            </Field>
                            <Field label="Code">
                                <span className="font-mono text-xs break-all">
                                    {e.file}:{e.line}
                                </span>
                            </Field>
                            {e.request_id && (
                                <Field label="Reference">
                                    <span className="font-mono text-xs break-all">{e.request_id}</span>{' '}
                                    <Button size="sm" variant="ghost" className="h-7 px-2" onClick={copyReference}>
                                        <Copy className="size-3.5" /> {copied ? 'Copied' : 'Copy'}
                                    </Button>
                                </Field>
                            )}
                        </dl>

                        <section>
                            <h3 className="mb-2 font-semibold">What the user did in the same request</h3>
                            {data.relatedActivity.length === 0 ? (
                                <p className="text-muted-foreground">Nothing was recorded in the audit trail before the error.</p>
                            ) : (
                                <ul className="divide-y rounded-md border">
                                    {data.relatedActivity.map((log) => (
                                        <li key={log.id} className="px-3 py-2">
                                            <code className="bg-muted rounded px-1.5 py-0.5 text-xs">{log.action}</code>{' '}
                                            <span className="text-muted-foreground text-xs">
                                                {formatDate(log.created_at, true)} · {log.user?.name ?? 'System'}
                                            </span>
                                            {log.details && <p className="mt-1 break-words">{log.details}</p>}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {e.request_id && (
                                <Link
                                    to={`/admin/audit-logs?request_id=${e.request_id}`}
                                    className="text-primary mt-2 inline-flex items-center gap-1 text-xs underline-offset-4 hover:underline"
                                >
                                    <ScrollText className="size-3.5" /> Open in the audit trail
                                </Link>
                            )}
                        </section>

                        {e.trace && (
                            <section>
                                <h3 className="mb-2 font-semibold">Stack trace</h3>
                                <pre className="bg-muted max-h-72 overflow-auto rounded-md p-3 text-xs leading-relaxed">{e.trace}</pre>
                            </section>
                        )}
                    </div>
                )}

                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        Close
                    </Button>
                    {e && (
                        <Button onClick={toggle} disabled={pending} variant={e.resolved_at ? 'outline' : 'default'}>
                            {e.resolved_at ? (
                                <>
                                    <RotateCcw className="size-4" /> Reopen
                                </>
                            ) : (
                                <>
                                    <CheckCircle2 className="size-4" /> Mark resolved
                                </>
                            )}
                        </Button>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <>
            <dt className="text-muted-foreground font-medium">{label}</dt>
            <dd className="min-w-0">{children}</dd>
        </>
    );
}

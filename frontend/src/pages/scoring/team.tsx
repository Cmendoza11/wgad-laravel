import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { StageBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useUser } from '@/contexts/auth';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api, errorMessage, validationErrors } from '@/lib/api';
import { formatDate } from '@/lib/gad';
import { type Paginated, type Proposal } from '@/types';
import { ClipboardCheck, LoaderCircle, RotateCcw, Undo2, UsersRound } from 'lucide-react';
import { useState } from 'react';
import { Link, useSearchParams } from 'react-router';

interface TeamData {
    toReview: Paginated<Proposal>;
    withHelpers: Paginated<Proposal>;
    leafCount: number;
}

/**
 * The main scorer's "Team review": proposals the other scorers scored and submitted back (validate the scores,
 * then return them to the proponent), and the proposals still with helpers, with their progress.
 */
export default function TeamReview() {
    const user = useUser();
    const flash = useFlash();
    const confirm = useConfirm();
    const [params, setParams] = useSearchParams();
    const query = params.toString();
    const { data, error, reload } = useApi<TeamData>(`/scoring/team${query ? `?${query}` : ''}`);
    const [sendingBack, setSendingBack] = useState<Proposal | null>(null);
    const [takingBack, setTakingBack] = useState<number | null>(null);

    const setPage = (key: string, page: number) => {
        const next = new URLSearchParams(params);
        next.set(key, String(page));
        setParams(next, { replace: true });
    };

    const takeBack = async (p: Proposal) => {
        const ok = await confirm({
            title: `Take "${p.title}" back?`,
            description: `It returns to you from ${p.helper?.name ?? 'the helper'}, with the scores saved so far.`,
            confirmLabel: 'Take back',
        });
        if (!ok) return;
        setTakingBack(p.id);
        try {
            const res = await api.post<{ message: string }>('/scoring/proposals/transfer', { proposal_ids: [p.id], scorer_id: user.id });
            flash.success(res.data.message.replace('was passed to', 'is back with'));
            await reload({ silent: true });
        } catch (e) {
            flash.error(errorMessage(e));
        } finally {
            setTakingBack(null);
        }
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'Team review', href: '/scoring/team' }]}>
            <Head title="Team review" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title="Team review"
                    description="Proposals you passed to other scorers. Validate the ones they submitted back, then return them to the proponent; follow the ones they are still scoring."
                />

                {!data ? (
                    <PageState error={error} onRetry={() => reload()} />
                ) : (
                    <>
                        <Card className="overflow-hidden py-0">
                            <CardHeader className="border-b py-4">
                                <CardTitle className="flex items-center gap-2">
                                    <ClipboardCheck className="size-4" /> Waiting for your review ({data.toReview.total})
                                </CardTitle>
                                <CardDescription>
                                    Scored by another scorer and submitted to you. Open one to check every score, change any you disagree with, and
                                    return it to the proponent, or send it back to the scorer with a note.
                                </CardDescription>
                            </CardHeader>
                            {data.toReview.data.length === 0 ? (
                                <p className="text-muted-foreground px-6 py-8 text-center text-sm">Nothing to review right now.</p>
                            ) : (
                                <>
                                    <div className="overflow-x-auto">
                                        <table className="data-table">
                                            <thead className="text-muted-foreground border-b text-left text-xs">
                                                <tr>
                                                    <th className="min-w-64 py-2 pr-4 pl-6 font-medium">Proposal</th>
                                                    <th className="w-44 py-2 pr-4 font-medium">Scored by</th>
                                                    <th className="w-40 py-2 pr-4 font-medium">Submitted to you</th>
                                                    <th className="w-64 py-2 pr-6 font-medium">
                                                        <span className="sr-only">Actions</span>
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y">
                                                {data.toReview.data.map((p) => (
                                                    <tr key={p.id}>
                                                        <td className="py-3 pr-4 pl-6">
                                                            <ProposalTitle proposal={p} />
                                                        </td>
                                                        <td className="py-3 pr-4 text-sm">{p.helper?.name ?? '—'}</td>
                                                        <td className="text-muted-foreground py-3 pr-4 text-xs whitespace-nowrap">
                                                            {formatDate(p.helper_submitted_at ?? null, true)}
                                                        </td>
                                                        <td className="py-3 pr-6">
                                                            <div className="flex justify-end gap-2">
                                                                {p.helper && (
                                                                    <Button variant="outline" size="sm" onClick={() => setSendingBack(p)}>
                                                                        <Undo2 className="size-4" /> Send back
                                                                    </Button>
                                                                )}
                                                                <Button size="sm" asChild>
                                                                    <Link to={`/scoring/${p.id}`}>Review &amp; return</Link>
                                                                </Button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    <div className="border-t px-6 py-3">
                                        <Pagination page={data.toReview} onPage={(page) => setPage('review_page', page)} />
                                    </div>
                                </>
                            )}
                        </Card>

                        <Card className="overflow-hidden py-0">
                            <CardHeader className="border-b py-4">
                                <CardTitle className="flex items-center gap-2">
                                    <UsersRound className="size-4" /> With other scorers ({data.withHelpers.total})
                                </CardTitle>
                                <CardDescription>
                                    Proposals you passed on that are still being reviewed or scored. Take one back at any time.
                                </CardDescription>
                            </CardHeader>
                            {data.withHelpers.data.length === 0 ? (
                                <p className="text-muted-foreground px-6 py-8 text-center text-sm">
                                    No proposal is with another scorer. Pass proposals on from Proposals.
                                </p>
                            ) : (
                                <>
                                    <div className="overflow-x-auto">
                                        <table className="data-table">
                                            <thead className="text-muted-foreground border-b text-left text-xs">
                                                <tr>
                                                    <th className="min-w-64 py-2 pr-4 pl-6 font-medium">Proposal</th>
                                                    <th className="w-44 py-2 pr-4 font-medium">Scorer</th>
                                                    <th className="w-36 py-2 pr-4 font-medium">Status</th>
                                                    <th className="w-44 py-2 pr-4 font-medium">Progress</th>
                                                    <th className="w-36 py-2 pr-6 font-medium">
                                                        <span className="sr-only">Actions</span>
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y">
                                                {data.withHelpers.data.map((p) => {
                                                    const scored = p.scored_items ?? 0;
                                                    const pct = data.leafCount ? Math.round((scored / data.leafCount) * 100) : 0;
                                                    return (
                                                        <tr key={p.id}>
                                                            <td className="py-3 pr-4 pl-6">
                                                                <ProposalTitle proposal={p} />
                                                            </td>
                                                            <td className="py-3 pr-4 text-sm">
                                                                {p.scorer?.name}
                                                                <span className="text-muted-foreground block text-xs">
                                                                    since {formatDate(p.assigned_at)}
                                                                </span>
                                                            </td>
                                                            <td className="py-3 pr-4">{p.stage && <StageBadge stage={p.stage} />}</td>
                                                            <td className="py-3 pr-4">
                                                                <span className="text-muted-foreground text-xs tabular-nums">
                                                                    {scored} / {data.leafCount} criteria
                                                                </span>
                                                                <div className="bg-muted mt-1 h-1.5 w-32 overflow-hidden rounded-full">
                                                                    <div className="bg-primary h-full rounded-full" style={{ width: `${pct}%` }} />
                                                                </div>
                                                            </td>
                                                            <td className="py-3 pr-6 text-right">
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() => takeBack(p)}
                                                                    disabled={takingBack !== null}
                                                                >
                                                                    {takingBack === p.id ? (
                                                                        <LoaderCircle className="size-4 animate-spin" />
                                                                    ) : (
                                                                        <RotateCcw className="size-4" />
                                                                    )}{' '}
                                                                    Take back
                                                                </Button>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                    <div className="border-t px-6 py-3">
                                        <Pagination page={data.withHelpers} onPage={(page) => setPage('helpers_page', page)} />
                                    </div>
                                </>
                            )}
                        </Card>
                    </>
                )}

                <SendBackDialog proposal={sendingBack} onClose={() => setSendingBack(null)} onDone={() => reload({ silent: true })} />
            </div>
        </AppLayout>
    );
}

function ProposalTitle({ proposal: p }: { proposal: Proposal }) {
    return (
        <>
            <p className="font-medium break-words">
                {p.title}
                {p.revision > 1 && (
                    <span className="bg-secondary ml-2 rounded px-1.5 py-0.5 align-middle text-xs font-semibold">Rev {p.revision}</span>
                )}
            </p>
            <p className="text-muted-foreground mt-0.5 text-xs">
                {p.sender?.name}
                {p.office && <span title={p.office.name}> · {p.office.code}</span>}
            </p>
        </>
    );
}

/**
 * Send a scored proposal back to the scorer who scored it, with a note on what to fix.
 */
function SendBackDialog({ proposal, onClose, onDone }: { proposal: Proposal | null; onClose: () => void; onDone: () => void }) {
    const flash = useFlash();
    const confirm = useConfirm();
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const close = () => {
        if (busy) return;
        setNote('');
        setErrors({});
        onClose();
    };

    const submit = async () => {
        if (!proposal?.helper) return;
        const ok = await confirm({
            title: `Send "${proposal.title}" back to ${proposal.helper.name}?`,
            description: `${proposal.helper.name} is notified with your note and can change the scores again.`,
            confirmLabel: 'Send back',
        });
        if (!ok) return;
        setBusy(true);
        setErrors({});
        try {
            await api.post('/scoring/proposals/transfer', { proposal_ids: [proposal.id], scorer_id: proposal.helper.id, note: note.trim() || null });
            flash.success(`'${proposal.title}' was sent back to ${proposal.helper.name}.`);
            setBusy(false);
            close();
            onDone();
        } catch (e) {
            setErrors(validationErrors(e) ?? { form: errorMessage(e) });
            setBusy(false);
        }
    };

    return (
        <Dialog open={proposal !== null} onOpenChange={(open) => !open && close()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Send back to {proposal?.helper?.name}?</DialogTitle>
                    <DialogDescription className="break-words">
                        "{proposal?.title}" goes back to their To score list with the scores they gave. Tell them what to check.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="send-back-note">Note to the scorer</Label>
                    <Textarea
                        id="send-back-note"
                        rows={3}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="e.g. Please re-check items 3.1 and 7: the proposal has a gender analysis in section 12."
                        maxLength={500}
                    />
                    <InputError message={errors.note ?? errors.scorer_id ?? errors.form} />
                </div>
                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={close} disabled={busy}>
                        Cancel
                    </Button>
                    <Button onClick={submit} disabled={busy}>
                        {busy ? <LoaderCircle className="size-4 animate-spin" /> : <Undo2 className="size-4" />} Send back
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

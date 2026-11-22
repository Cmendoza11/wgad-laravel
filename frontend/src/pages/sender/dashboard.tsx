import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { DocxDropzone, ProposalItem, ReviseDialog } from '@/components/sender-proposal';
import { StatCard } from '@/components/stat-card';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import { useAppInfo } from '@/hooks/use-app-info';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api, validationErrors } from '@/lib/api';
import { type Office, type Proposal } from '@/types';
import { CheckCircle2, ChevronRight, Clock, FileStack, FileUp, Inbox, LoaderCircle, ShieldAlert, Sparkles } from 'lucide-react';
import { type FormEventHandler, useRef, useState } from 'react';
import { Link } from 'react-router';

interface SenderData {
    proposals: Proposal[];
    stats: { total: number; pending: number; now_grading: number; finished: number; rejected: number };
    offices: Office[];
    defaultOfficeId: number | null;
    maxUploadKb: number;
}

export default function SenderDashboard() {
    const { data, error, reload } = useApi<SenderData>('/sender/proposals');

    return (
        <AppLayout breadcrumbs={[{ title: 'My Proposals', href: '/sender' }]}>
            <Head title="My Proposals" />
            {!data ? <PageState error={error} onRetry={() => reload()} /> : <Dashboard {...data} onChange={() => reload({ silent: true })} />}
        </AppLayout>
    );
}

function Dashboard({ proposals, stats, offices, defaultOfficeId, maxUploadKb, onChange }: SenderData & { onChange: () => void }) {
    const [revising, setRevising] = useState<Proposal | null>(null);
    const { run, pending } = useAction();
    const confirm = useConfirm();

    const withdraw = async (p: Proposal) => {
        const ok = await confirm({
            title: `Withdraw "${p.title}"?`,
            description: "It is removed from the GAD office's queue. You can submit it again later as a new proposal.",
            confirmLabel: 'Withdraw',
            tone: 'destructive',
        });
        if (!ok) return;
        run(() => api.delete(`/sender/proposals/${p.id}`), onChange);
    };

    const tiles = [
        { label: 'Total submitted', value: stats.total, icon: FileStack, tone: 'violet', hint: 'All your proposals' },
        { label: 'Pending', value: stats.pending, icon: Clock, tone: 'amber', hint: 'Waiting for the scorer to accept' },
        { label: 'Being scored', value: stats.now_grading, icon: LoaderCircle, tone: 'blue', hint: 'Accepted, now scoring or scored' },
        {
            label: 'Finished',
            value: stats.finished,
            icon: CheckCircle2,
            tone: 'emerald',
            hint: `Results available${stats.rejected ? ` · ${stats.rejected} rejected` : ''}`,
        },
    ] as const;

    return (
        <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
            <PageHeader
                eyebrow="Proponent"
                title="My proposals"
                description="Submit project proposals for GAD evaluation, follow their progress and download your results."
            />

            <div data-tour="sender-stats" className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                {tiles.map((t) => (
                    <StatCard key={t.label} {...t} />
                ))}
            </div>

            <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <SubmitForm offices={offices} defaultOfficeId={defaultOfficeId} maxUploadKb={maxUploadKb} onSubmitted={onChange} />

                <Card data-tour="sender-list">
                    <CardHeader className="flex-row items-start justify-between gap-3 space-y-0">
                        <div className="space-y-1.5">
                            <CardTitle>Latest proposals</CardTitle>
                            <CardDescription>
                                Scores appear here once a GAD scorer returns your proposal. You can revise and resubmit it afterwards.
                            </CardDescription>
                        </div>
                        {stats.total > 0 && (
                            <Button variant="outline" size="sm" asChild className="shrink-0">
                                <Link to="/sender/proposals">
                                    View all ({stats.total}) <ChevronRight className="size-4" />
                                </Link>
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent>
                        {proposals.length === 0 ? (
                            <div className="text-muted-foreground flex flex-col items-center gap-3 rounded-lg border border-dashed py-12 text-center text-sm">
                                <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                                    <Inbox className="size-6" />
                                </span>
                                <span>
                                    <span className="text-foreground block font-medium">No proposals yet</span>
                                    Submit your first proposal with the form.
                                </span>
                            </div>
                        ) : (
                            <ul className="divide-y">
                                {proposals.map((p) => (
                                    <ProposalItem
                                        key={p.id}
                                        proposal={p}
                                        busy={pending}
                                        onWithdraw={() => withdraw(p)}
                                        onRevise={() => setRevising(p)}
                                    />
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>

            <ReviseDialog
                proposal={revising}
                maxUploadKb={maxUploadKb}
                onClose={() => setRevising(null)}
                onSubmitted={() => {
                    setRevising(null);
                    onChange();
                }}
            />
        </div>
    );
}

function SubmitForm({
    offices,
    defaultOfficeId,
    maxUploadKb,
    onSubmitted,
}: {
    offices: Office[];
    defaultOfficeId: number | null;
    maxUploadKb: number;
    onSubmitted: () => void;
}) {
    const { success } = useFlash();
    const confirm = useConfirm();
    const { aiLocal, aiProvider } = useAppInfo();
    const initialOffice = offices.some((o) => o.id === defaultOfficeId) ? String(defaultOfficeId) : '';
    const { data, setData, post, processing, errors, reset, progress } = useForm<{
        title: string;
        office_id: string;
        budget: string;
        file: File | null;
    }>({
        title: '',
        office_id: initialOffice,
        budget: '',
        file: null,
    });
    const [fileKey, setFileKey] = useState(0);
    const [reading, setReading] = useState(false);
    const [filled, setFilled] = useState<string[]>([]);
    const [fileError, setFileError] = useState<string | null>(null);
    const latestFile = useRef<File | null>(null);

    /**
     * A picked document is checked by the server right away and its title, college/office and budget are filled
     * in. Every value stays editable; a refused file is cleared with the reason shown.
     */
    const pickFile = async (file: File | null) => {
        latestFile.current = file;
        setData('file', file);
        setFilled([]);
        setFileError(null);
        if (!file) return;

        setReading(true);
        try {
            const body = new FormData();
            body.append('file', file);
            const res = await api.post<{ title: string | null; office_id: number | null; budget: number | null }>('/sender/proposals/autofill', body);
            if (latestFile.current !== file) return;

            const done: string[] = [];
            if (res.data.title) {
                setData('title', res.data.title);
                done.push('title');
            }
            if (res.data.office_id && offices.some((o) => o.id === res.data.office_id)) {
                setData('office_id', String(res.data.office_id));
                done.push('college / office');
            }
            if (res.data.budget) {
                setData('budget', String(res.data.budget));
                done.push('budget');
            }
            setFilled(done);
        } catch (e) {
            if (latestFile.current !== file) return;
            const problems = validationErrors(e);
            if (problems?.file) {
                // The server refused the document: do not keep it selected.
                setFileError(problems.file);
                latestFile.current = null;
                setData('file', null);
                setFileKey((k) => k + 1);
            }
        } finally {
            if (latestFile.current === file || latestFile.current === null) setReading(false);
        }
    };

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        const office = offices.find((o) => String(o.id) === data.office_id);
        const ok = await confirm({
            title: `Submit "${data.title || 'this proposal'}" to the GAD office?`,
            description: `It is filed under ${office?.name ?? 'the selected college/office'} with a proposed budget of PHP ${data.budget || '0'}. Check the details: once a scorer accepts it, you can no longer withdraw it.`,
            confirmLabel: 'Submit proposal',
        });
        if (!ok) return;
        post<{ message: string }>('/sender/proposals', {
            forceFormData: true,
            onSuccess: (res) => {
                success(res.data.message);
                reset('title', 'budget', 'file');
                setFileKey((k) => k + 1);
                setFilled([]);
                onSubmitted();
            },
        });
    };

    return (
        <Card data-tour="sender-form">
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <FileUp className="size-5" /> Submit a proposal
                </CardTitle>
                <CardDescription>
                    Pick your Word document (.docx, up to {Math.round(maxUploadKb / 1024)} MB): the title, college/office and budget are filled in
                    from it for you.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-5">
                    <div data-tour="sender-upload" className="grid gap-2">
                        <Label htmlFor="file">Proposal document</Label>
                        <DocxDropzone id="file" key={fileKey} file={data.file} onFile={pickFile} />
                        {reading && (
                            <p className="text-muted-foreground flex items-center gap-2 text-xs" role="status">
                                <LoaderCircle className="size-3.5 animate-spin" /> Checking the document and reading its details…
                            </p>
                        )}
                        {!reading && data.file && (
                            <p className="flex items-start gap-2 text-xs text-emerald-700 dark:text-emerald-400" role="status">
                                <Sparkles className="mt-0.5 size-3.5 shrink-0" />
                                {filled.length > 0
                                    ? `Filled in from your document: ${filled.join(', ')}. Check the values before submitting.`
                                    : 'The document passed the security check. Fill in the details below.'}
                            </p>
                        )}
                        <InputError message={fileError ?? errors.file} />
                    </div>

                    <div data-tour="sender-details" className="grid gap-5">
                        <div className="grid gap-2">
                            <Label htmlFor="title">Proposal title</Label>
                            <Input
                                id="title"
                                value={data.title}
                                onChange={(e) => setData('title', e.target.value)}
                                placeholder="e.g. Livelihood training for women farmers"
                                maxLength={255}
                                required
                            />
                            <InputError message={errors.title} />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="office_id">College / office</Label>
                                <Select value={data.office_id} onValueChange={(v) => setData('office_id', v)}>
                                    <SelectTrigger id="office_id">
                                        <SelectValue placeholder="Select…" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {offices.map((o) => (
                                            <SelectItem key={o.id} value={String(o.id)}>
                                                {o.name} ({o.code})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.office_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="budget">Proposed budget (PHP)</Label>
                                <Input
                                    id="budget"
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    step="0.01"
                                    value={data.budget}
                                    onChange={(e) => setData('budget', e.target.value)}
                                    placeholder="0.00"
                                    required
                                />
                                <InputError message={errors.budget} />
                            </div>
                        </div>
                    </div>

                    <div data-tour="sender-submit" className="grid gap-5">
                        <p className="text-muted-foreground flex gap-2 rounded-md border px-3 py-2 text-xs">
                            <ShieldAlert className="size-4 shrink-0" aria-hidden />
                            <span>
                                Data privacy notice:{' '}
                                {aiLocal
                                    ? "the text of your proposal is read by an AI model running on the university's own server (it is not sent to an outside AI company) to suggest scores,"
                                    : `the text of your proposal is sent to an external AI service (${aiProvider}) to suggest scores,`}{' '}
                                which a GAD scorer then reviews. Remove personal or confidential information that does not need to be evaluated (RA
                                10173, Data Privacy Act of 2012).
                            </span>
                        </p>

                        {progress !== null && (
                            <div className="bg-muted h-1.5 overflow-hidden rounded-full" aria-label="Upload progress">
                                <div className="bg-primary h-full transition-all" style={{ width: `${progress}%` }} />
                            </div>
                        )}

                        <InputError message={errors.form} />
                        <Button type="submit" disabled={processing || reading || !data.file}>
                            {processing && <LoaderCircle className="size-4 animate-spin" />}
                            Submit proposal
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api } from '@/lib/api';
import { formatDate, formatItemCode, formatScore } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Question } from '@/types';
import { FileSpreadsheet, LoaderCircle, Pencil, Search } from 'lucide-react';
import { useMemo, useState } from 'react';

export default function Questions() {
    const { data, error, reload } = useApi<{ questions: Question[] }>('/admin/questions');
    const questions = useMemo(() => data?.questions ?? [], [data]);
    const [editing, setEditing] = useState<Question | null>(null);
    const [search, setSearch] = useState('');
    const { success } = useFlash();
    const { run, pending: syncing } = useAction();
    const form = useForm({ question_text: '', max_score: '' });
    const confirm = useConfirm();

    const visible = useMemo(() => {
        const term = search.trim().toLowerCase();
        return term ? questions.filter((q) => formatItemCode(q.item_code).includes(term) || q.question_text.toLowerCase().includes(term)) : questions;
    }, [questions, search]);

    const mainTotal = questions.filter((q) => q.is_active && !q.parent_code).reduce((s, q) => s + Number(q.max_score), 0);

    const openEdit = (q: Question) => {
        form.setData({ question_text: q.question_text, max_score: String(q.max_score) });
        form.clearErrors();
        setEditing(q);
    };

    const save = async () => {
        if (!editing) return;
        const ok = await confirm({
            title: `Save checklist item ${formatItemCode(editing.item_code)}?`,
            description: 'Scorers see the new wording and maximum score on every proposal from now on. Scores already saved are kept.',
            confirmLabel: 'Save item',
        });
        if (!ok) return;
        form.put<{ message: string }>(`/admin/questions/${editing.id}`, {
            onSuccess: (res) => {
                success(res.data.message);
                setEditing(null);
                reload({ silent: true });
            },
        });
    };

    const sync = async () => {
        const ok = await confirm({
            title: 'Reload the checklist from the Excel template?',
            description: 'Every item is read again from the template, so edits made here are overwritten. Saved scores are kept.',
            confirmLabel: 'Reload checklist',
            tone: 'destructive',
        });
        if (!ok) return;
        run(
            () => api.post('/admin/questions/sync'),
            () => reload({ silent: true }),
        );
    };

    return (
        <AppLayout breadcrumbs={[{ title: 'GAD Checklist', href: '/admin/questions' }]}>
            <Head title="GAD Checklist" />
            {!data ? (
                <PageState error={error} onRetry={() => reload()} />
            ) : (
                <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                    <PageHeader
                        eyebrow="Administration"
                        title="GAD checklist"
                        description={
                            <>
                                {questions.length} items from the HGDG “Proj Design” template. Main items total {formatScore(mainTotal)} points; items
                                with sub-items score the sum of their sub-items.
                            </>
                        }
                        actions={
                            <Button variant="outline" onClick={sync} disabled={syncing}>
                                {syncing ? <LoaderCircle className="size-4 animate-spin" /> : <FileSpreadsheet className="size-4" />}
                                Reload from Excel template
                            </Button>
                        }
                    />
                    <Card className="overflow-hidden">
                        <div className="bg-muted/30 border-b px-5 py-4">
                            <div className="relative w-full sm:w-72">
                                <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Filter items"
                                    className="pl-9"
                                    aria-label="Filter items"
                                />
                            </div>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="data-table">
                                <thead className="text-muted-foreground border-b text-left text-xs">
                                    <tr>
                                        <th className="py-2 pr-4 font-medium">Item</th>
                                        <th className="py-2 pr-4 font-medium">Question</th>
                                        <th className="py-2 pr-4 text-right font-medium">Max</th>
                                        <th className="py-2 pr-4 font-medium">Allowed scores</th>
                                        <th className="py-2 pr-4 font-medium">Last edited</th>
                                        <th className="py-2">
                                            <span className="sr-only">Edit</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {visible.map((q) => (
                                        <tr key={q.id} className={cn('align-top', !q.is_active && 'opacity-50')}>
                                            <td className={cn('py-3 pr-4 font-semibold tabular-nums', q.parent_code && 'pl-4 font-normal')}>
                                                {formatItemCode(q.item_code)}
                                            </td>
                                            <td className="max-w-xl py-3 pr-4 whitespace-pre-line">{q.question_text}</td>
                                            <td className="py-3 pr-4 text-right tabular-nums">{formatScore(q.max_score)}</td>
                                            <td className="py-3 pr-4 whitespace-nowrap tabular-nums">
                                                {q.allowed_scores.map(formatScore).join(' / ')}
                                            </td>
                                            <td className="text-muted-foreground py-3 pr-4 text-xs whitespace-nowrap">
                                                {formatDate(q.updated_at)}
                                                {q.editor && <span className="block">by {q.editor.name}</span>}
                                            </td>
                                            <td className="py-3 text-right">
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    onClick={() => openEdit(q)}
                                                    aria-label={`Edit item ${formatItemCode(q.item_code)}`}
                                                >
                                                    <Pencil className="size-4" />
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Card>
                </div>
            )}

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                <DialogContent className="sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Edit item {editing ? formatItemCode(editing.item_code) : ''}</DialogTitle>
                        <DialogDescription>
                            Allowed scores are read from “(possible scores: …)” in the text, otherwise 0, half and the maximum.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="question_text">Question</Label>
                            <Textarea
                                id="question_text"
                                rows={6}
                                value={form.data.question_text}
                                onChange={(e) => form.setData('question_text', e.target.value)}
                            />
                            <InputError message={form.errors.question_text} />
                        </div>
                        <div className="grid gap-2 sm:w-40">
                            <Label htmlFor="max_score">Maximum score</Label>
                            <Input
                                id="max_score"
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={form.data.max_score}
                                onChange={(e) => form.setData('max_score', e.target.value)}
                            />
                            <InputError message={form.errors.max_score} />
                        </div>
                        <InputError message={form.errors.form} />
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline">Cancel</Button>
                        </DialogClose>
                        <Button onClick={save} disabled={form.processing}>
                            {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                            Save
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useFlash } from '@/contexts/flash';
import { api, errorMessage, validationErrors } from '@/lib/api';
import { formatScore, MAX_TOTAL } from '@/lib/gad';
import { History, LoaderCircle } from 'lucide-react';
import { useState } from 'react';

export interface RescoreTarget {
    id: number;
    title: string;
    total_score: number | null;
}

/**
 * Asks for the reason before a returned proposal is reopened for re-scoring. The earlier result is kept in the
 * proposal's history on the server, and the proponent is told why it is being scored again.
 */
export function RescoreDialog({
    proposal,
    onClose,
    onReopened,
    send = (id, reason) => api.post<{ message: string }>(`/scoring/${id}/rescore`, { reason }),
}: {
    proposal: RescoreTarget | null;
    onClose: () => void;
    onReopened: (id: number) => void;
    /** Sends the request; defaults to the scorer's own re-score route. Administrators reopen through the proposal list. */
    send?: (id: number, reason: string) => Promise<{ data: { message: string } }>;
}) {
    const flash = useFlash();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const close = () => {
        if (saving) return;
        setReason('');
        setError(null);
        onClose();
    };

    const submit = async () => {
        if (!proposal) return;
        setSaving(true);
        setError(null);
        try {
            const res = await send(proposal.id, reason);
            flash.success(res.data.message);
            setReason('');
            onReopened(proposal.id);
        } catch (e) {
            setError(validationErrors(e)?.reason ?? errorMessage(e));
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog open={proposal !== null} onOpenChange={(open) => !open && close()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Re-score this proposal?</DialogTitle>
                    <DialogDescription>
                        {proposal && (
                            <>
                                "{proposal.title}" goes back to scoring with its item scores kept, so you only change what needs changing. Its current
                                result ({formatScore(proposal.total_score)} / {MAX_TOTAL}) and files stay in its history, and the proponent is told
                                why it is being scored again.
                            </>
                        )}
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="rescore-reason">Reason for re-scoring</Label>
                    <Textarea
                        id="rescore-reason"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        rows={3}
                        maxLength={1000}
                        placeholder="e.g. Item 6.2 was scored before the proponent's attachment was checked."
                    />
                    <InputError message={error ?? undefined} />
                </div>
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="outline" disabled={saving}>
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button onClick={submit} disabled={saving || reason.trim().length < 5}>
                        {saving ? <LoaderCircle className="size-4 animate-spin" /> : <History className="size-4" />}
                        Re-score
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useFlash } from '@/contexts/flash';
import { api, errorMessage } from '@/lib/api';
import { LoaderCircle, Trash2 } from 'lucide-react';
import { useState } from 'react';

/**
 * Confirms moving a proposal to the scorer's "Recently deleted", where it can be restored as it was.
 */
export function DeleteProposalDialog({
    proposal,
    onClose,
    onDeleted,
}: {
    proposal: { id: number; title: string } | null;
    onClose: () => void;
    onDeleted: () => void;
}) {
    const flash = useFlash();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const remove = async () => {
        if (!proposal) return;
        setBusy(true);
        setError(null);
        try {
            const res = await api.delete<{ message: string }>(`/scoring/${proposal.id}`);
            flash.success(res.data.message);
            onClose();
            onDeleted();
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog
            open={proposal !== null}
            onOpenChange={(open) => {
                if (!open && !busy) {
                    setError(null);
                    onClose();
                }
            }}
        >
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Delete this proposal?</DialogTitle>
                    <DialogDescription className="break-words">
                        "{proposal?.title}" moves to Recently deleted, with its scores, AI results and files. While it is there it is hidden from you
                        and from the proponent. Restore it from Recently deleted at any time.
                    </DialogDescription>
                </DialogHeader>
                {error && <p className="text-destructive text-sm">{error}</p>}
                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="outline" disabled={busy}>
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button variant="destructive" onClick={remove} disabled={busy}>
                        {busy ? <LoaderCircle className="size-4 animate-spin" /> : <Trash2 className="size-4" />} Delete
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

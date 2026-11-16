import { Button } from '@/components/ui/button';
import { apiUrl } from '@/lib/api';
import { cn } from '@/lib/utils';
import { Check, Copy, FileSpreadsheet, FileText } from 'lucide-react';
import { useState } from 'react';

/**
 * The GAD evaluator's comment for the proposal's "Reviewed and Checked by" block, with a copy button.
 */
export function GadRemark({ remark, className, label = "GAD evaluator's comment" }: { remark: string; className?: string; label?: string }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(remark);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div className={cn('rounded-md border bg-emerald-50/60 px-3 py-2 dark:bg-emerald-950/30 print:bg-white', className)}>
            <div className="flex items-start gap-2">
                <div className="min-w-0 flex-1">
                    <p className="text-muted-foreground text-xs font-medium">{label}</p>
                    <p className="mt-0.5 text-sm">
                        <span className="text-muted-foreground">Comment: </span>
                        <span className="underline underline-offset-2">{remark}</span>
                    </p>
                </div>
                <Button type="button" variant="ghost" size="sm" className="shrink-0 print:hidden" onClick={copy} aria-label="Copy the GAD comment">
                    {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
                    {copied ? 'Copied' : 'Copy'}
                </Button>
            </div>
        </div>
    );
}

/**
 * Downloads produced when a proposal is returned: the filled GAD Score Form and the proposal with the GAD comment.
 */
export function EvaluationDownloads({
    baseUrl,
    hasScoreForm,
    hasReviewedDocument,
    size = 'sm',
}: {
    /** e.g. /proposals/12 or /proposals/12/revisions/3 */
    baseUrl: string;
    hasScoreForm: boolean;
    hasReviewedDocument: boolean;
    size?: 'sm' | 'default';
}) {
    return (
        <>
            {hasScoreForm && (
                <Button variant="outline" size={size} asChild>
                    <a href={apiUrl(`${baseUrl}/graded`)} title="Filled GAD Score Form (Excel), ready to print">
                        <FileSpreadsheet className="size-4" /> GAD Score Form
                    </a>
                </Button>
            )}
            {hasReviewedDocument && (
                <Button variant="outline" size={size} asChild>
                    <a href={apiUrl(`${baseUrl}/reviewed`)} title="The proposal (Word) with the GAD comment written in">
                        <FileText className="size-4" /> Proposal with GAD comment
                    </a>
                </Button>
            )}
        </>
    );
}

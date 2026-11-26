import { DocumentViewer } from '@/components/document-viewer';
import { ProposalHistory } from '@/components/proposal-history';
import { outlineSections } from '@/lib/doc-outline';
import { formatItemCode } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type DocSection } from '@/types';
import { ChevronRight, ClipboardList, MessageSquareText, PenLine } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

type View = 'document' | 'sections' | 'lines' | 'comments' | 'history';

export interface PanelComment {
    itemCode: string;
    comment: string | null;
    recommendation: string | null;
}

interface Props {
    url: string;
    mimeType: string;
    filename: string;
    sections: DocSection[];
    comments: PanelComment[];
    /** Section to reveal; the nonce lets the same section be revealed twice in a row. */
    focus: { section: number; nonce: number } | null;
    /** Shows the proposal's history in its own tab; `historyVersion` reloads it after a change. */
    proposalId?: number;
    historyVersion?: string;
}

/**
 * The proposal in five views: the rendered file, its detected sections, numbered lines, the scoring comments, and
 * the proposal's history.
 */
export function DocumentPanel({ url, mimeType, filename, sections, comments, focus, proposalId, historyVersion }: Props) {
    const [view, setView] = useState<View>(sections.length ? 'sections' : 'document');
    // Project details, one item per subheading, and the signatories (display only; section numbers are kept).
    const outline = useMemo(() => outlineSections(sections), [sections]);
    const [open, setOpen] = useState<Set<string>>(() => new Set(outline.slice(0, 3).map((item) => item.key)));
    const container = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!focus) return;
        const item = outline.find((i) => i.sections.includes(focus.section));
        if (!item) return;
        setView('sections');
        setOpen((o) => new Set(o).add(item.key));
        // wait for the item to render expanded before scrolling to it
        requestAnimationFrame(() => {
            container.current?.querySelector(`#doc-item-${item.key}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    }, [focus, outline]);

    const toggle = (key: string) =>
        setOpen((o) => {
            const next = new Set(o);
            if (next.has(key)) next.delete(key);
            else next.add(key);
            return next;
        });

    const views: { id: View; label: string; disabled?: boolean }[] = [
        { id: 'document', label: 'Document' },
        { id: 'sections', label: 'Sections', disabled: !sections.length },
        { id: 'lines', label: 'Lines', disabled: !sections.length },
        { id: 'comments', label: 'Comments' },
        ...(proposalId !== undefined ? [{ id: 'history' as const, label: 'History' }] : []),
    ];

    // line numbers run continuously across sections
    const lineStarts = sections.reduce<number[]>((starts, s, i) => [...starts, i === 0 ? 0 : starts[i - 1] + sections[i - 1].lines.length], []);
    const withComments = comments.filter((c) => c.comment || c.recommendation);

    return (
        <div className="flex h-full min-h-0 flex-col rounded-md border">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2">
                <p className="text-muted-foreground min-w-0 truncate text-xs">
                    <span className="text-foreground font-medium">{filename}</span>
                    {outline.length > 0 && ` · ${outline.length} sections`}
                </p>
                <div className="bg-muted flex rounded-md p-0.5" role="tablist" aria-label="Document view">
                    {views.map((v) => (
                        <button
                            key={v.id}
                            type="button"
                            role="tab"
                            aria-selected={view === v.id}
                            disabled={v.disabled}
                            onClick={() => setView(v.id)}
                            className={cn(
                                'rounded px-2.5 py-1 text-xs font-medium transition-colors disabled:opacity-40',
                                view === v.id ? 'bg-background shadow-sm' : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {v.label}
                        </button>
                    ))}
                </div>
            </div>

            <div ref={container} className="min-h-0 flex-1 overflow-y-auto">
                {view === 'document' && (
                    <div className="h-full p-2">
                        <DocumentViewer url={url} mimeType={mimeType} filename={filename} />
                    </div>
                )}

                {view === 'sections' && (
                    <ol className="divide-y">
                        {outline.map((item, index) => {
                            const isOpen = open.has(item.key);
                            const label =
                                item.kind === 'details' ? (
                                    <ClipboardList className="size-3.5" />
                                ) : item.kind === 'signatories' ? (
                                    <PenLine className="size-3.5" />
                                ) : (
                                    outline.slice(0, index + 1).filter((i) => i.kind === 'section').length
                                );
                            return (
                                <li key={item.key} id={`doc-item-${item.key}`} className="scroll-mt-2">
                                    <button
                                        type="button"
                                        onClick={() => toggle(item.key)}
                                        aria-expanded={isOpen}
                                        className="hover:bg-accent/50 flex w-full items-center gap-2 px-3 py-2 text-left"
                                    >
                                        <ChevronRight
                                            className={cn('text-muted-foreground size-4 shrink-0 transition-transform', isOpen && 'rotate-90')}
                                        />
                                        <span
                                            className={cn(
                                                'flex h-5 min-w-5 items-center justify-center rounded px-1.5 text-xs font-semibold tabular-nums',
                                                item.kind === 'section' ? 'bg-secondary' : 'bg-primary/10 text-primary',
                                            )}
                                        >
                                            {label}
                                        </span>
                                        <span className="min-w-0 flex-1 truncate text-sm font-medium" title={item.title}>
                                            {item.title}
                                        </span>
                                        <span className="text-muted-foreground shrink-0 text-xs tabular-nums">
                                            {item.lines.length} {item.lines.length === 1 ? 'line' : 'lines'}
                                        </span>
                                    </button>
                                    {isOpen && item.lines.length > 0 && (
                                        <div className="space-y-1.5 px-3 pb-3 pl-12 text-sm leading-relaxed">
                                            {item.lines.map((line, i) =>
                                                line.heading ? (
                                                    <p key={i} className="pt-1.5 font-semibold break-words">
                                                        {line.text}
                                                    </p>
                                                ) : (
                                                    <p key={i} className="break-words">
                                                        {line.text}
                                                    </p>
                                                ),
                                            )}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ol>
                )}

                {view === 'lines' && (
                    <table className="w-full text-sm">
                        <tbody>
                            {sections.map((s, i) => (
                                <SectionLines key={s.number} section={s} startAt={lineStarts[i]} />
                            ))}
                        </tbody>
                    </table>
                )}

                {view === 'history' && proposalId !== undefined && (
                    <ProposalHistory proposalId={proposalId} version={historyVersion} className="p-4" />
                )}

                {view === 'comments' &&
                    (withComments.length === 0 ? (
                        <div className="text-muted-foreground flex flex-col items-center gap-2 py-16 text-center text-sm">
                            <MessageSquareText className="size-6" />
                            No comments or AI recommendations yet.
                        </div>
                    ) : (
                        <ul className="divide-y">
                            {withComments.map((c) => (
                                <li key={c.itemCode} className="space-y-1 px-3 py-3 text-sm">
                                    <span className="bg-secondary rounded px-1.5 py-0.5 text-xs font-semibold tabular-nums">
                                        Item {formatItemCode(c.itemCode)}
                                    </span>
                                    {c.comment && <p className="whitespace-pre-line">{c.comment}</p>}
                                    {c.recommendation && (
                                        <p className="text-muted-foreground">
                                            <span className="font-medium">AI recommendation:</span> {c.recommendation}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    ))}
            </div>
        </div>
    );
}

function SectionLines({ section, startAt }: { section: DocSection; startAt: number }) {
    return (
        <>
            <tr className="bg-muted/60">
                <td colSpan={2} className="px-3 py-1.5 text-xs font-semibold">
                    {section.number}. {section.title}
                </td>
            </tr>
            {section.lines.map((line, i) => (
                <tr key={i} className="align-top">
                    <td className="text-muted-foreground w-12 px-3 py-0.5 text-right text-xs tabular-nums select-none">{startAt + i + 1}</td>
                    <td className="py-0.5 pr-3 break-words">{line}</td>
                </tr>
            ))}
        </>
    );
}

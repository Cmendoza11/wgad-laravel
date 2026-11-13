import { DocumentViewer } from '@/components/document-viewer';
import { cn } from '@/lib/utils';
import { type DocSection } from '@/types';
import { ChevronRight, MessageSquareText } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type View = 'document' | 'sections' | 'lines' | 'comments';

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
}

/**
 * The proposal in four views: the rendered file, its detected sections, numbered lines, and the scoring comments.
 */
export function DocumentPanel({ url, mimeType, filename, sections, comments, focus }: Props) {
    const [view, setView] = useState<View>(sections.length ? 'sections' : 'document');
    const [open, setOpen] = useState<Set<number>>(() => new Set(sections.slice(0, 3).map((s) => s.number)));
    const container = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!focus) return;
        setView('sections');
        setOpen((o) => new Set(o).add(focus.section));
        // wait for the section to render expanded before scrolling to it
        requestAnimationFrame(() => {
            container.current?.querySelector(`#doc-section-${focus.section}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    }, [focus]);

    const toggle = (n: number) =>
        setOpen((o) => {
            const next = new Set(o);
            if (next.has(n)) next.delete(n);
            else next.add(n);
            return next;
        });

    const views: { id: View; label: string; disabled?: boolean }[] = [
        { id: 'document', label: 'Document' },
        { id: 'sections', label: 'Sections', disabled: !sections.length },
        { id: 'lines', label: 'Lines', disabled: !sections.length },
        { id: 'comments', label: 'Comments' },
    ];

    // line numbers run continuously across sections
    const lineStarts = sections.reduce<number[]>((starts, s, i) => [...starts, i === 0 ? 0 : starts[i - 1] + sections[i - 1].lines.length], []);
    const withComments = comments.filter((c) => c.comment || c.recommendation);

    return (
        <div className="flex h-full min-h-0 flex-col rounded-md border">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2">
                <p className="text-muted-foreground min-w-0 truncate text-xs">
                    <span className="text-foreground font-medium">{filename}</span>
                    {sections.length > 0 && ` · ${sections.length} sections detected`}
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
                        {sections.map((s) => {
                            const isOpen = open.has(s.number);
                            return (
                                <li key={s.number} id={`doc-section-${s.number}`} className="scroll-mt-2">
                                    <button
                                        type="button"
                                        onClick={() => toggle(s.number)}
                                        aria-expanded={isOpen}
                                        className="hover:bg-accent/50 flex w-full items-center gap-2 px-3 py-2 text-left"
                                    >
                                        <ChevronRight
                                            className={cn('text-muted-foreground size-4 shrink-0 transition-transform', isOpen && 'rotate-90')}
                                        />
                                        <span className="bg-secondary rounded px-1.5 py-0.5 text-xs font-semibold tabular-nums">{s.number}</span>
                                        <span className="min-w-0 flex-1 truncate text-sm font-medium">{s.title}</span>
                                        <span className="text-muted-foreground shrink-0 text-xs tabular-nums">
                                            {s.line_count} {s.line_count === 1 ? 'line' : 'lines'}
                                        </span>
                                    </button>
                                    {isOpen && s.lines.length > 0 && (
                                        <div className="space-y-1.5 px-3 pb-3 pl-12 text-sm leading-relaxed">
                                            {s.lines.map((line, i) => (
                                                <p key={i} className="break-words">
                                                    {line}
                                                </p>
                                            ))}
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
                                    <span className="bg-secondary rounded px-1.5 py-0.5 text-xs font-semibold tabular-nums">Item {c.itemCode}</span>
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

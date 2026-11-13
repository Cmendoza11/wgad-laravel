import { type ReactNode } from 'react';

/** Title row at the top of a page: optional eyebrow, title, description and actions on the right. */
export function PageHeader({
    title,
    description,
    eyebrow,
    actions,
}: {
    title: ReactNode;
    description?: ReactNode;
    eyebrow?: string;
    actions?: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div className="min-w-0 space-y-1">
                {eyebrow && <p className="text-primary text-xs font-semibold tracking-wider uppercase">{eyebrow}</p>}
                <h1 className="text-2xl font-semibold tracking-tight break-words">{title}</h1>
                {description && <p className="text-muted-foreground max-w-3xl text-sm">{description}</p>}
            </div>
            {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
        </div>
    );
}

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
        // The title keeps at least ~18rem; when the actions do not fit beside it they wrap onto their own line
        // (phones, and tablets with the sidebar open) instead of squeezing the title one letter per line.
        <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
            <div className="min-w-[min(100%,18rem)] flex-1 space-y-1">
                {eyebrow && <p className="text-primary text-xs font-semibold tracking-wider uppercase">{eyebrow}</p>}
                <h1 className="text-2xl font-semibold tracking-tight break-words">{title}</h1>
                {description && <p className="text-muted-foreground max-w-3xl text-sm">{description}</p>}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:[&>*]:flex-1">{actions}</div>}
        </div>
    );
}

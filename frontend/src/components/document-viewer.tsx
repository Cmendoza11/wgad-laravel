import { Button } from '@/components/ui/button';
import { sanitizeHtml } from '@/lib/sanitize-html';
import { Download, FileWarning, LoaderCircle } from 'lucide-react';
import { useEffect, useState } from 'react';

const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

/**
 * PDFs use the browser's built-in viewer; DOCX is converted to HTML with mammoth.
 * Legacy .doc files can't be rendered in the browser, so they get a download button.
 */
export function DocumentViewer({ url, mimeType, filename }: { url: string; mimeType: string; filename: string }) {
    const isPdf = mimeType === 'application/pdf';
    const isDocx = mimeType === DOCX || filename.toLowerCase().endsWith('.docx');

    const [html, setHtml] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!isDocx) return;
        let cancelled = false;
        setHtml(null);
        setError(null);

        (async () => {
            try {
                const res = await fetch(url, { credentials: 'include', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) throw new Error(`Could not load the file (HTTP ${res.status}).`);
                const buffer = await res.arrayBuffer();
                const mammoth = await import('mammoth');
                const result = await mammoth.convertToHtml({ arrayBuffer: buffer });
                // Uploaded documents are untrusted: strip anything that could run script or restyle the page.
                if (!cancelled) setHtml(sanitizeHtml(result.value) || '<p><em>This document has no text content.</em></p>');
            } catch (e) {
                if (!cancelled) setError(e instanceof Error ? e.message : 'Could not render this document.');
            }
        })();

        return () => {
            cancelled = true;
        };
    }, [url, isDocx]);

    const downloadButton = (
        <Button variant="outline" size="sm" asChild>
            <a href={`${url}?download=1`}>
                <Download className="size-4" /> Download original
            </a>
        </Button>
    );

    if (isPdf) {
        return <iframe src={url} title={filename} className="h-full min-h-[70vh] w-full rounded-md border bg-white" />;
    }

    if (isDocx && !error) {
        if (html === null) {
            return (
                <div className="text-muted-foreground flex min-h-[40vh] items-center justify-center gap-2 text-sm">
                    <LoaderCircle className="size-4 animate-spin" /> Rendering document…
                </div>
            );
        }
        return (
            <article
                className="docx-preview h-full overflow-y-auto rounded-md border bg-white p-6 text-sm leading-relaxed text-neutral-900"
                // sanitized above: formatting tags only, safe links, raster data-URI images
                dangerouslySetInnerHTML={{ __html: html }}
            />
        );
    }

    return (
        <div className="flex min-h-[40vh] flex-col items-center justify-center gap-3 rounded-md border border-dashed p-6 text-center">
            <FileWarning className="text-muted-foreground size-8" />
            <p className="text-sm">{error ?? 'This file type cannot be previewed in the browser.'}</p>
            {downloadButton}
        </div>
    );
}

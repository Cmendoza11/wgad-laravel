import { API_PREFIX, API_URL } from '@/lib/api';

/**
 * File links to the API (proposal documents, score forms, exports) are fetched by the page instead of being followed
 * by the browser. Sanctum only accepts the session cookie from a request it can tell came from this site (Referer
 * or Origin), and a plain link opened in a new tab, or a download the browser restarts, can arrive without either:
 * the server then answered 401 and the browser saved that error as "file.json" ("Needs authorization").
 * A fetch from the page always carries them. Pages keep writing ordinary <a href={apiUrl(...)}> links.
 */
const FILE_LINK_PREFIX = `${API_URL}${API_PREFIX}/`;

/** Types the browser shows in a tab; everything else (Word, Excel) is saved as a file. */
const VIEWABLE = /^(application\/pdf|image\/|text\/plain)/;

export const FLASH_ERROR_EVENT = 'flash:error';

function filenameFrom(disposition: string | null, fallback: string): string {
    if (!disposition) return fallback;
    const encoded = /filename\*=UTF-8''([^;]+)/i.exec(disposition);
    if (encoded) return decodeURIComponent(encoded[1]);
    const plain = /filename="?([^";]+)"?/i.exec(disposition);
    return plain ? plain[1] : fallback;
}

function saveBlob(blob: Blob, filename: string): void {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

async function messageOf(res: Response): Promise<string> {
    if (res.status === 401 || res.status === 419) return 'Your session has ended. Please sign in again, then retry the download.';
    if (res.status === 403) return 'You are not allowed to open this file.';
    if (res.status === 404) return 'This file is no longer available.';
    if (res.status === 429) return 'Too many downloads in a short time. Please wait a minute and try again.';
    try {
        const body = (await res.json()) as { message?: string };
        if (body.message) return body.message;
    } catch {
        // not JSON: fall through to the generic message
    }
    return `The file could not be downloaded (HTTP ${res.status}).`;
}

export async function openApiFile(href: string, newTab: boolean): Promise<void> {
    try {
        const res = await fetch(href, { credentials: 'include', headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) throw new Error(await messageOf(res));

        const blob = await res.blob();
        const disposition = res.headers.get('content-disposition');
        const fallback = decodeURIComponent(new URL(href, window.location.origin).pathname.split('/').pop() || 'download');
        const inline = !disposition || disposition.toLowerCase().startsWith('inline');

        // A PDF asked for in a new tab opens there (the click still counts as the user's, so it is not a blocked
        // pop-up); a Word or Excel file, or a blocked tab, is saved instead.
        if (newTab && inline && VIEWABLE.test(blob.type)) {
            const url = URL.createObjectURL(blob);
            if (window.open(url, '_blank')) {
                setTimeout(() => URL.revokeObjectURL(url), 60_000);
                return;
            }
            URL.revokeObjectURL(url);
        }
        saveBlob(blob, filenameFrom(disposition, fallback));
    } catch (e) {
        const message = e instanceof TypeError ? 'Cannot reach the server. Please check your connection.' : (e as Error).message;
        window.dispatchEvent(new CustomEvent(FLASH_ERROR_EVENT, { detail: message }));
    }
}

/** Handle plain left-clicks on API file links anywhere in the app (installed once, like the table labels). */
export function startApiFileLinks(): void {
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = (event.target as Element | null)?.closest?.('a[href]') as HTMLAnchorElement | null;
        if (!link || link.hasAttribute('download')) return;
        const href = link.href;
        const absolutePrefix = new URL(FILE_LINK_PREFIX, window.location.origin).href;
        if (!href.startsWith(absolutePrefix)) return;

        event.preventDefault();
        void openApiFile(href, link.target === '_blank');
    });
}

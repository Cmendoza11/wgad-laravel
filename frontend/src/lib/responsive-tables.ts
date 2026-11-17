/**
 * Tables on small screens. A <table class="data-table"> (and the scorer board's .stage-table) shows as a table while
 * it fits its box, and as a stack of cards when it would otherwise scroll sideways (see app.css, data-layout="cards").
 * The fit is measured on the table's own box, so it follows the real space: a phone, a tablet with the sidebar open,
 * a half-width dashboard panel, a rotated tablet. Card cells need their column name, so the header text is copied
 * into data-label on every body cell. Pages do nothing: tables already on the page and any React renders later are
 * handled.
 */
const TABLES = 'table.data-table, table.stage-table';

/** Copy each column's header text onto that column's body cells (as data-label). */
function label(table: HTMLTableElement): void {
    const headers = [...table.querySelectorAll<HTMLTableCellElement>('thead th')].map((th) => th.textContent?.trim() ?? '');
    if (headers.length === 0) return;

    table.querySelectorAll<HTMLTableRowElement>('tbody tr, tfoot tr').forEach((row) => {
        let column = 0;
        for (const cell of row.cells) {
            const text = headers[column] ?? '';
            if (cell.getAttribute('data-label') !== text) cell.setAttribute('data-label', text);
            column += cell.colSpan || 1;
        }
    });
}

/** Table while it fits its box; cards when it would overflow. Measured in table form, so the answer is stable. */
function fit(table: HTMLTableElement): void {
    const box = table.parentElement;
    if (!box || box.clientWidth === 0) return; // hidden (collapsed section, inactive tab): decide when it shows

    const before = table.dataset.layout;
    table.dataset.layout = 'table';
    const overflows = table.offsetWidth > box.clientWidth + 1;
    const next = overflows ? 'cards' : 'table';
    if (before !== next || table.dataset.layout !== next) table.dataset.layout = next;
}

const watched = new WeakSet<Element>();
let resizeObserver: ResizeObserver | null = null;

export function layoutTables(root: ParentNode = document): void {
    root.querySelectorAll<HTMLTableElement>(TABLES).forEach((table) => {
        label(table);
        fit(table);
        const box = table.parentElement;
        if (box && resizeObserver && !watched.has(box)) {
            watched.add(box);
            resizeObserver.observe(box);
        }
    });
}

let started = false;

/** Keep labels and layouts current while the app runs (lists reload, pages change, the window resizes). */
export function startTableLabels(): void {
    if (started || typeof MutationObserver === 'undefined') return;
    started = true;

    // A timeout rather than requestAnimationFrame: it also runs while the tab is in the background, so tables
    // rendered there are already laid out when the user comes back.
    let queued = false;
    const schedule = () => {
        if (queued) return;
        queued = true;
        setTimeout(() => {
            queued = false;
            layoutTables();
        }, 0);
    };

    if (typeof ResizeObserver !== 'undefined') resizeObserver = new ResizeObserver(schedule);
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
    window.addEventListener('resize', schedule);
    schedule();
}

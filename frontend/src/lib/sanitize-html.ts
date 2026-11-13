/**
 * Allow-list sanitizer for HTML converted from uploaded Word files (mammoth). Proposals come from any registered user,
 * so their HTML is untrusted: only formatting tags survive, links must be http(s)/mailto/in-page, images must be raster
 * data URIs, and ids are prefixed so document content cannot shadow globals (DOM clobbering).
 */

// prettier-ignore
const ALLOWED_TAGS = new Set([
    'a', 'b', 'blockquote', 'br', 'caption', 'code', 'col', 'colgroup', 'div', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img',
    'li', 'ol', 'p', 'pre', 's', 'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
]);

/** Removed together with everything inside them. */
// prettier-ignore
const DROPPED_TAGS = new Set([
    'base', 'button', 'embed', 'form', 'iframe', 'input', 'link', 'math', 'meta', 'noscript', 'object', 'script', 'select', 'style', 'svg',
    'template', 'textarea',
]);

const ALLOWED_ATTRIBUTES: Record<string, string[]> = {
    a: ['href'],
    img: ['src', 'alt'],
    td: ['colspan', 'rowspan'],
    th: ['colspan', 'rowspan'],
};

const ID_PREFIX = 'doc-';

const SAFE_LINK = /^(https?:|mailto:)/i;
const SAFE_IMAGE = /^data:image\/(png|jpe?g|gif|webp|bmp);base64,/i;

export function sanitizeHtml(html: string): string {
    const doc = new DOMParser().parseFromString(`<!doctype html><body>${html}</body>`, 'text/html');
    cleanChildren(doc.body);
    return doc.body.innerHTML;
}

function cleanChildren(parent: Element) {
    for (const element of Array.from(parent.children)) {
        const tag = element.tagName.toLowerCase();

        if (DROPPED_TAGS.has(tag)) {
            element.remove();
            continue;
        }

        cleanChildren(element);

        if (!ALLOWED_TAGS.has(tag)) {
            // Unknown wrapper: keep its (already cleaned) content.
            element.replaceWith(...Array.from(element.childNodes));
            continue;
        }

        cleanAttributes(element, tag);
    }
}

function cleanAttributes(element: Element, tag: string) {
    const id = element.getAttribute('id');
    const allowed = ALLOWED_ATTRIBUTES[tag] ?? [];

    for (const attribute of Array.from(element.attributes)) {
        if (!allowed.includes(attribute.name.toLowerCase())) element.removeAttribute(attribute.name);
    }

    if (id) element.setAttribute('id', ID_PREFIX + id.replace(/[^\w-]/g, ''));

    if (tag === 'a') {
        const href = compact(element.getAttribute('href'));
        if (href.startsWith('#')) {
            element.setAttribute('href', `#${ID_PREFIX}${href.slice(1).replace(/[^\w-]/g, '')}`);
        } else if (SAFE_LINK.test(href)) {
            element.setAttribute('target', '_blank');
            element.setAttribute('rel', 'noopener noreferrer nofollow');
        } else {
            element.removeAttribute('href');
        }
    }

    if (tag === 'img' && !SAFE_IMAGE.test(compact(element.getAttribute('src')))) {
        element.removeAttribute('src');
    }
}

/** Browsers ignore whitespace and control characters inside URL schemes ("java\tscript:"), so the check must too. */
function compact(value: string | null): string {
    // eslint-disable-next-line no-control-regex
    return (value ?? '').replace(/[\u0000- ]/g, '');
}

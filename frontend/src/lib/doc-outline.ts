import { type DocSection } from '@/types';

/**
 * The "Sections" view of a proposal, grouped the way a GAD scorer reads it:
 *   - "Project details": the header fields (project title, proponent, head of agency, contact person, cost,
 *     duration, source of fund), which the parser sees as many one-line headings;
 *   - the project description, one item per subheading ("A. Background/Rationale", "B. Objectives", ...), with
 *     smaller headings inside it shown as sub-headings instead of items of their own;
 *   - "Signatories": "Prepared by", "Reviewed by", "Approved" and the names under them.
 * Only the display is grouped. The parser's section numbers (used by the AI and the "Lines" view) are unchanged;
 * each item remembers which of them it holds.
 */
export interface OutlineLine {
    text: string;
    /** A smaller heading kept inside the item, not a line of text. */
    heading?: boolean;
}

export interface OutlineItem {
    key: string;
    title: string;
    kind: 'details' | 'section' | 'signatories';
    /** The parser's section numbers this item holds. */
    sections: number[];
    lines: OutlineLine[];
}

/** "PROJECT TITLE : ...", "SOURCE OF FUND: ...": a short label, a colon, a value. */
const FIELD = /^[A-Za-z][A-Za-z /&()'.-]{1,40}\s*:\s*\S/;
/** The heading that starts the body of the proposal. */
const BODY_START = /^(\s*([A-Z]|[IVX]+|\d+)[.)]\s*)?(project\s+description|background|rationale|introduction)\b/i;
/** A lettered, numbered or Roman subheading: "A. Background", "II. OBJECTIVES", "3) Budget". */
const NUMBERED = /^\s*([A-Z]|[IVXLC]+|\d+)[.)]\s+\S/;
/** The line or heading where the signature block starts. */
const SIGNATURE = /^(prepared|submitted|reviewed|checked|noted|recommending|recommended|endorsed|certified|attested|verified|approved)\b.*:?\s*$/i;
/** A person's name as signed: a middle initial ("JUAN P. DELA CRUZ") or a degree after a comma. */
const NAME = /(\b[A-Z]\.(\s|$)|,\s*(Ph\.?\s?D|Ed\.?\s?D|MSIT|MIT|MBM|MBA|MAEd|MA|MS|DPA|LPT|CPA|RN|Jr\.?|Sr\.?)\b)/;

function sectionLines(s: DocSection): OutlineLine[] {
    return s.lines.map((text) => ({ text }));
}

export function outlineSections(sections: DocSection[]): OutlineItem[] {
    if (sections.length === 0) return [];

    const items: OutlineItem[] = [];
    let index = 0;

    // 1. Project details: everything before the body, when it reads like header fields.
    const bodyAt = sections.findIndex((s) => BODY_START.test(s.title));
    const headerEnd = bodyAt === -1 ? 0 : bodyAt;
    const header = sections.slice(0, headerEnd);
    if (header.some((s) => FIELD.test(s.title) || s.lines.some((l) => FIELD.test(l)))) {
        items.push({
            key: 'details',
            title: 'Project details',
            kind: 'details',
            sections: header.map((s) => s.number),
            lines: header.flatMap((s) => [{ text: s.title }, ...sectionLines(s)]),
        });
        index = headerEnd;
    }

    // 2. The body up to the signature block; 3. the signatories; then any annex after them.
    const body: DocSection[] = [];
    const signatories: OutlineItem = { key: 'signatories', title: 'Signatories', kind: 'signatories', sections: [], lines: [] };
    let signing = false;
    const annex: DocSection[] = [];

    for (; index < sections.length; index++) {
        const s = sections[index];
        if (!signing) {
            if (SIGNATURE.test(s.title)) {
                signing = true;
            } else {
                const at = s.lines.findIndex((l) => SIGNATURE.test(l));
                if (at === -1) {
                    body.push(s);
                    continue;
                }
                // The signature block starts inside this section: its text stays in the body.
                body.push({ ...s, lines: s.lines.slice(0, at), line_count: at });
                signatories.sections.push(s.number);
                signatories.lines.push(...s.lines.slice(at).map((text) => ({ text })));
                signing = true;
                continue;
            }
        }
        // Inside the signature block: names (and the "Approved:" style labels) belong to it; the first other
        // heading (an annex such as a program flow) ends it.
        if (signing && (NAME.test(s.title) || SIGNATURE.test(s.title))) {
            signatories.sections.push(s.number);
            signatories.lines.push({ text: s.title }, ...sectionLines(s));
            continue;
        }
        annex.push(...sections.slice(index));
        break;
    }

    items.push(...outlineBody(body));
    if (signatories.sections.length) items.push(signatories);
    items.push(...annex.map(asItem));

    return items;
}

function asItem(s: DocSection): OutlineItem {
    return { key: `s${s.number}`, title: s.title, kind: 'section', sections: [s.number], lines: sectionLines(s) };
}

const isCaps = (title: string) => {
    const letters = title.replace(/[^\p{L}]/gu, '');
    return letters.length >= 4 && letters === letters.toUpperCase();
};

/**
 * The project description, one item per subheading. The level of a heading comes from how the document writes it:
 * lettered or numbered subheadings ("A. Background") when there are any, else ALL-CAPS headings when the document
 * mixes them with Title-case ones. A lower heading ("General Objective", "Phase 1: ...") becomes a sub-heading inside
 * the item before it. The "PROJECT DESCRIPTION" heading itself only groups the items, so it is not one.
 */
function outlineBody(body: DocSection[]): OutlineItem[] {
    let leading: number[] = [];
    if (body.length && body[0].lines.length === 0 && /project\s+description/i.test(body[0].title)) {
        leading = [body[0].number];
        body = body.slice(1);
    }

    const numbered = body.filter((s) => NUMBERED.test(s.title)).length >= 2;
    const caps = body.filter((s) => isCaps(s.title)).length;
    const byCase = !numbered && caps > 0 && caps < body.length;
    const isTop = (s: DocSection) => (numbered ? NUMBERED.test(s.title) : byCase ? isCaps(s.title) : true);

    const items: OutlineItem[] = [];
    for (const s of body) {
        const current = items[items.length - 1];
        if (!isTop(s) && current) {
            current.sections.push(s.number);
            current.lines.push({ text: s.title, heading: true }, ...sectionLines(s));
        } else {
            items.push(asItem(s));
        }
    }
    if (items.length && leading.length) items[0].sections.unshift(...leading);

    return items;
}

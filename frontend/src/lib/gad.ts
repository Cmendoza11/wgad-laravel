import { type GadRating, type ProposalStage, type ProposalStatus, type Role } from '@/types';

export const statusLabels: Record<ProposalStatus, string> = {
    pending: 'Pending',
    now_grading: 'Now Grading',
    finished: 'Finished',
    rejected: 'Rejected',
};

export const stageLabels: Record<ProposalStage, string> = {
    pending: 'Pending',
    accepted: 'Accepted',
    now_scoring: 'Now scoring',
    scored: 'Scored',
    finished: 'Finished',
    rejected: 'Rejected',
};

export const ratingLabels: Record<GadRating, string> = {
    invisible: 'GAD is invisible',
    conditional_pass: 'Conditional Pass',
    gender_sensitive: 'Gender-Sensitive',
    gender_responsive: 'Gender-Responsive',
};

export const roleLabels: Record<Role, string> = {
    admin: 'Admin',
    scorer: 'GAD Scorer',
    sender: 'Proponent',
};

export const MAX_TOTAL = 20;

const peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });

export function formatPeso(value: number | null | undefined): string {
    if (value === null || value === undefined) return '—';
    return peso.format(Number(value));
}

/** Ratings below "Gender-Sensitive" (score under 8) did not pass the GAD test and should be revised. */
export function needsRevision(rating: GadRating | null): boolean {
    return rating === 'invisible' || rating === 'conditional_pass';
}

/** Checklist item numbers as the HGDG GAD Score Form prints them: main items "1.0" … "10.0", sub-items "3.1". */
export function formatItemCode(code: string): string {
    return /^\d+$/.test(code) ? `${code}.0` : code;
}

export function formatScore(value: number | null | undefined): string {
    if (value === null || value === undefined) return '—';
    return String(Math.round(Number(value) * 100) / 100);
}

export function formatDate(value: string | null | undefined, withTime = false): string {
    if (!value) return '—';
    return new Date(value).toLocaleString('en-PH', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        ...(withTime ? { hour: '2-digit', minute: '2-digit' } : {}),
    });
}

export function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

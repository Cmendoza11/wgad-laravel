import { LucideIcon } from 'lucide-react';

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export interface AppNotification {
    id: string;
    title: string;
    message: string;
    url: string | null;
    read: boolean;
    created_at: string;
}

export type Role = 'admin' | 'scorer' | 'sender';

/** A college or office of the campus. */
export interface Office {
    id: number;
    name: string;
    code: string;
    is_active?: boolean;
    users_count?: number;
    proposals_count?: number;
}

export interface AppInfo {
    institution: string;
    campus: string;
    office: string;
    /** The AI runs on the university's own machine (Ollama), so proposals are not sent to an outside company. */
    aiLocal: boolean;
    /** Who runs the AI model, e.g. "Google Gemini", for the data privacy notice. */
    aiProvider: string;
    /** The server has a Google OAuth client, so "Continue with Google" is offered. */
    googleLogin: boolean;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role: Role;
    office_id: number | null;
    office?: Office | null;
    is_active: boolean;
    /** Still on the e-mailed one-time password: must choose their own before anything else. */
    must_change_password?: boolean;
    /** The main scorer chosen in Admin → Settings: shares proposals out and reviews what helpers scored. */
    is_main_scorer?: boolean;
    last_login_at: string | null;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}

export type ProposalStatus = 'pending' | 'now_grading' | 'finished' | 'rejected';

/** Where a proposal is in the review: finer than its status (see App\\Enums\\ProposalStage). */
export type ProposalStage = 'pending' | 'accepted' | 'now_scoring' | 'scored' | 'finished' | 'rejected';

export type GadRating = 'invisible' | 'conditional_pass' | 'gender_sensitive' | 'gender_responsive';

export interface UserSummary {
    id: number;
    name: string;
    email?: string;
}

/** An active scorer offered for assignment, with the number of proposals they are grading now. */
export interface ScorerOption extends UserSummary {
    grading_count: number;
}

export interface Proposal {
    id: number;
    title: string;
    status: ProposalStatus;
    /** 1 for the first submission, +1 for every revised document. */
    revision: number;
    office_id: number | null;
    office?: Office | null;
    original_filename: string;
    mime_type: string;
    file_size: number;
    budget: number | null;
    total_score: number | null;
    rating: GadRating | null;
    /** Share of the budget attributable to GAD (HGDG), fixed when the proposal is returned. */
    gad_attribution_percent: number | null;
    gad_budget: number | null;
    scoring_notes: string | null;
    has_graded_excel: boolean;
    /** The proposal with the GAD evaluator's comment written in is available (returned evaluations). */
    has_reviewed_document: boolean;
    /** e.g. "Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test)." */
    gad_remark: string | null;
    submitted_at: string | null;
    assigned_at: string | null;
    returned_at: string | null;
    created_at: string;
    updated_at?: string;
    sender?: UserSummary;
    scorer?: UserSummary | null;
    scored_items?: number;
    /** Present in the scorer's Proposals list and the proponent's list. */
    stage?: ProposalStage;
    /** Where the proposal is in the review (proponent's list and admin's proposal list). */
    progress?: ProgressStep[];
    /** Why the scorer rejected it (ready-made reason plus note), when rejected. */
    rejection_text?: string | null;
    rejected_at?: string | null;
    accepted_at?: string | null;
    /** The main scorer passed it to the scorer now holding it (main scorer's list). */
    with_helper?: boolean;
    /** The current user may pass it to another scorer. */
    can_transfer?: boolean;
    /** The scorer who helped score it for the main scorer, and when they submitted it back. */
    helper?: UserSummary | null;
    helper_submitted_at?: string | null;
    revisions?: ProposalRevision[];
    latest_revision?: ProposalRevision | null;
}

/** A returned evaluation of an earlier version of a proposal. */
export interface ProposalRevision {
    id: number;
    revision: number;
    title: string;
    original_filename: string;
    budget: number | null;
    total_score: number | null;
    rating: GadRating | null;
    gad_attribution_percent: number | null;
    scoring_notes: string | null;
    has_graded_excel: boolean;
    /** The proposal with the GAD evaluator's comment written in is available (returned evaluations). */
    has_reviewed_document: boolean;
    /** e.g. "Proposed project is gender-sensitive with 13.5 GAD Score (Project passes the GAD test)." */
    gad_remark: string | null;
    submitted_at: string | null;
    returned_at: string | null;
    scorer?: UserSummary | null;
    proposal_id: number;
    /** "revision": the proponent sent a new document; "rescore": the result before the scorer scored it again. */
    kind?: 'revision' | 'rescore';
    /** Why it was re-scored (rescore rows). */
    reason?: string | null;
    /** The proposal this evaluation belongs to (in the scorer's history). */
    proposal?: Proposal;
}

export interface Question {
    id: number;
    item_code: string;
    parent_code: string | null;
    category: string;
    question_text: string;
    max_score: number;
    allowed_scores: number[];
    sort_order: number;
    is_active: boolean;
    updated_at: string;
    editor?: UserSummary | null;
}

export interface AuditLog {
    id: number;
    action: string;
    details: string | null;
    ip_address: string | null;
    created_at: string;
    user: (UserSummary & { role?: Role }) | null;
    proposal: { id: number; title: string } | null;
    request_id: string | null;
}

/** One step of a proposal's progress line (App\Services\Gad\ProposalProgress). */
export interface ProgressStep {
    key: 'submitted' | 'received' | 'accepted' | 'scoring' | 'returned';
    label: string;
    state: 'done' | 'current' | 'upcoming' | 'failed';
    at: string | null;
    detail: string | null;
}

/** An unhandled server error or failed background job (Admin → Error Logs). */
export interface ErrorLog {
    id: number;
    source: 'web' | 'background';
    exception: string;
    message: string;
    file: string | null;
    line: number | null;
    method: string | null;
    url: string | null;
    route: string | null;
    ip_address: string | null;
    request_id: string | null;
    occurrences: number;
    first_seen_at: string;
    last_seen_at: string;
    resolved_at: string | null;
    user: (UserSummary & { role?: Role }) | null;
    resolver: { id: number; name: string } | null;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: { url: string | null; label: string; active: boolean }[];
}

export interface Option {
    value: string;
    label: string;
}

export type AiItemStatus = 'pending' | 'scoring' | 'scored' | 'failed';

export type AiRunStatus = 'queued' | 'running' | 'paused' | 'completed' | 'failed';

export interface AiItem {
    status: AiItemStatus;
    ai_score: number | null;
    analysis: string | null;
    recommendation: string | null;
    evidence_sections: number[];
    error: string | null;
    attempts: number;
    model: string | null;
    evaluated_at: string | null;
}

export interface AiState {
    configured: boolean;
    supported: boolean;
    model: string;
    status: AiRunStatus | null;
    message: string | null;
    started_at: string | null;
    finished_at: string | null;
    items: Record<number, AiItem>;
}

export interface DocSection {
    number: number;
    title: string;
    lines: string[];
    line_count: number;
}

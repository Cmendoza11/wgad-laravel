import { type Role } from '@/types';

/**
 * The guided tours (contexts/walkthrough.tsx). The ids must match WalkthroughController::TOURS on the server,
 * which remembers the ones a user finished or skipped.
 *
 * Each tour stays on one page (no jumping between pages mid-tour) and keeps to a handful of steps: the sidebar is
 * explained one group at a time, and pages with more to explain get their own short tour the first time they open.
 */
export type TourId = 'proponent' | 'scorer' | 'scorer-inbox' | 'scoring-page' | 'admin';

export interface TourStep {
    title: string;
    body: string;
    /** CSS selector of the element to highlight; without one the step is a card in the middle of the screen. */
    target?: string;
    /** On phones and small tablets the sidebar is folded away: highlight this instead (the menu button). */
    mobileTarget?: string;
    /** Skip the step when its element is not on this user's screen (e.g. a proposal with results). */
    optional?: boolean;
}

export interface Tour {
    title: string;
    /** What the tour is about, on Settings → Walkthrough. */
    description: string;
    /** The page the tour runs on; it starts by itself there the first time. Null: the page starts it itself. */
    home: string | null;
    /** The first card offers "Start the tour" or "Not now". */
    intro?: boolean;
    steps: TourStep[];
}

const menuButton = '[data-sidebar="trigger"]';
const menuGroup = (name: string) => `[data-tour="nav-${name}"]`;
const bell = 'button[aria-label^="Notifications"]';
const account = '[data-sidebar="footer"]';
const refresher = 'To see a tour again later, open your account menu → Settings → Walkthrough.';

export const TOURS: Record<TourId, Tour> = {
    proponent: {
        title: 'Getting started',
        description: 'Submitting a proposal, following its progress and getting your results.',
        home: '/sender',
        intro: true,
        steps: [
            {
                title: 'Welcome to WGAD Flow',
                body: 'Send your project proposals to the GAD office and follow them until a GAD scorer returns your results. This takes under a minute.',
            },
            {
                target: '[data-tour="sender-form"]',
                title: 'Submit a proposal',
                body: 'Choose your Word file (.docx, up to 10 MB). The title, college or office and budget are filled in from it. Check them, read the privacy notice, then submit.',
            },
            {
                target: '[data-tour="sender-list"]',
                title: 'Your proposals',
                body: 'Everything you sent, with its status. While a proposal is still pending you can withdraw it.',
            },
            {
                target: 'ol[aria-label="Proposal progress"]',
                optional: true,
                title: 'Follow its progress',
                body: 'Submitted, received by a GAD scorer, accepted, scoring, and results returned. The current step is highlighted.',
            },
            {
                target: '[data-tour="sender-results"]',
                optional: true,
                title: 'Results and files',
                body: "Your score, HGDG rating and the scorer's note, with the GAD Score Form (Excel) and your proposal with the GAD comment to download. Didn't pass? Submit a revision.",
            },
            {
                target: bell,
                title: 'Stay updated',
                body: `You are notified when a proposal is accepted, not accepted or returned. ${refresher}`,
            },
        ],
    },

    scorer: {
        title: 'Getting started',
        description: 'Your menu, the proposals to score and where updates appear.',
        home: '/scoring',
        intro: true,
        steps: [
            {
                title: 'Welcome, GAD scorer',
                body: 'You review proposals from proponents and score them with the HGDG Project Design checklist. Here is where everything is.',
            },
            {
                target: menuGroup('evaluation'),
                mobileTarget: menuButton,
                title: 'Your menu',
                body: 'Proposals: new ones to accept or reject. To score: the ones you accepted. Scored proposals and Recently deleted keep your history. Team review shows work shared with other scorers.',
            },
            {
                target: '[data-tour="toscore-list"]',
                title: 'To score',
                body: 'Open an accepted proposal to score it. The first time, a short tour explains the scoring page.',
            },
            {
                target: bell,
                title: 'Notifications',
                body: 'New proposals, proposals sent back by other scorers and other updates appear here.',
            },
            {
                target: account,
                mobileTarget: menuButton,
                title: 'Need a refresher?',
                body: 'Your account menu has Settings → Walkthrough, where you can see any tour again.',
            },
        ],
    },

    'scorer-inbox': {
        title: 'Proposals page',
        description: 'Accepting or rejecting new proposals, and sharing them with other scorers.',
        home: '/scoring/proposals',
        steps: [
            {
                target: '[role="tablist"][aria-label="Review stages"]',
                title: 'Review stages',
                body: 'Pending, accepted, now scoring, scored, finished and rejected. Click a status card to list its proposals.',
            },
            {
                target: '#stage-panel',
                title: 'Accept or reject',
                body: 'Open a pending proposal with Review, read it, then accept it for scoring or reject it with one of the ready-made reasons.',
            },
            {
                target: '[data-tour="inbox-transfer"]',
                optional: true,
                title: 'Share the work',
                body: 'As the main scorer, tick proposals to pass them to other scorers. They score them and send them back to you to return.',
            },
        ],
    },

    'scoring-page': {
        title: 'Scoring page',
        description: 'Each part of the page where you score a proposal.',
        home: null,
        steps: [
            {
                target: '[data-tour="score-summary"]',
                title: 'Running score',
                body: 'The total out of 20, the items scored and the HGDG rating so far. It updates as you score.',
            },
            {
                target: '[data-tour="score-total"]',
                title: 'Total at the bottom',
                body: 'The total GAD score, rating and budget attribution also stay at the bottom of the page while you work down the checklist.',
            },
            {
                target: 'section[aria-label="Proposal document"]',
                title: 'The proposal',
                body: 'Read it as a document, by sections or line by line. Section numbers match the evidence the WGAD Assistant cites.',
            },
            {
                target: '[data-tour="score-ai"]',
                title: 'WGAD Assistant',
                body: 'Ask the AI to suggest a score, an explanation and a recommendation for every item. It is advice only: nothing counts until you accept or change it.',
            },
            {
                target: 'article[id^="criterion-"]',
                title: 'Score each item',
                body: 'Accept the AI score or pick another allowed score, and add a comment if needed. Everything saves as you click.',
            },
            {
                target: '[data-tour="score-actions"]',
                title: 'Finish',
                body: 'When every item is scored, click Finished. The proponent gets your note, the GAD Score Form (Excel) and their proposal with the GAD comment.',
            },
        ],
    },

    admin: {
        title: 'Getting started',
        description: 'The dashboard and what each part of the menu is for.',
        home: '/admin',
        intro: true,
        steps: [
            {
                title: 'Welcome, administrator',
                body: 'You monitor the GAD evaluation and manage the system; the GAD scorers do the scoring. Here is a quick look around.',
            },
            {
                target: '[data-tour="admin-kpis"]',
                title: 'Dashboard',
                body: 'Proposals waiting, being scored and finished, scores, budgets and turnaround. Click a card to open that list.',
            },
            {
                target: menuGroup('monitoring'),
                mobileTarget: menuButton,
                title: 'Monitoring',
                body: 'Proposals: every proposal with its status, progress and CSV export. File Manager: all files by year, college and proposal, downloadable as ZIP.',
            },
            {
                target: menuGroup('administration'),
                mobileTarget: menuButton,
                title: 'Administration',
                body: 'Users (approve accounts, add users with a one-time password, change roles), Colleges & Offices, and the GAD Checklist.',
            },
            {
                target: menuGroup('system'),
                mobileTarget: menuButton,
                title: 'System',
                body: 'Audit and Error Logs for traceability, the Recycle Bin to restore deleted items, and Settings for assignment, the WGAD Assistant, sign-in security and this walkthrough.',
            },
            {
                target: account,
                mobileTarget: menuButton,
                title: 'Need a refresher?',
                body: 'Your account menu has Settings → Walkthrough, where anyone can see a tour again.',
            },
        ],
    },
};

const MAIN_TOUR: Record<Role, TourId> = { sender: 'proponent', scorer: 'scorer', admin: 'admin' };

export function tourForRole(role: Role): TourId {
    return MAIN_TOUR[role];
}

/** The tours a role can see on Settings → Walkthrough. */
export function toursForRole(role: Role): TourId[] {
    return role === 'scorer' ? ['scorer', 'scorer-inbox', 'scoring-page'] : [MAIN_TOUR[role]];
}

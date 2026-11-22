import { type Role } from '@/types';

/**
 * The guided tours (contexts/walkthrough.tsx). The ids must match WalkthroughController::TOURS on the server,
 * which remembers the ones a user finished or skipped.
 */
export type TourId = 'proponent' | 'scorer' | 'scoring-page' | 'admin';

export interface TourStep {
    title: string;
    body: string;
    /** CSS selector of the element to highlight; without one the step is a card in the middle of the screen. */
    target?: string;
    /** Page to open first, when the step is on another page. */
    route?: string;
    /** Skip the step when its element is not on this user's screen (e.g. tools only the main scorer has). */
    optional?: boolean;
}

export interface Tour {
    title: string;
    /** What the tour is about, on Settings → Walkthrough. */
    description: string;
    /** The page where the tour starts by itself the first time; null when a page starts it (the scoring page). */
    home: string | null;
    steps: TourStep[];
}

const nav = (url: string) => `a[data-sidebar="menu-button"][href="${url}"]`;
const bell = 'button[aria-label^="Notifications"]';
const account = '[data-sidebar="footer"]';

export const TOURS: Record<TourId, Tour> = {
    proponent: {
        title: 'Proponent tour',
        description: 'Submitting a proposal, following its progress and getting your results.',
        home: '/sender',
        steps: [
            {
                title: 'Welcome to WGAD Flow',
                body: 'WGAD Flow sends your project proposals to the GAD office, where a GAD scorer evaluates them with the HGDG checklist. This short tour shows where everything is. You can start it again any time from Settings → Walkthrough.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-stats"]',
                title: 'Your proposals at a glance',
                body: 'How many proposals you submitted, and how many are pending, being scored or finished.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-upload"]',
                title: '1. Pick your proposal',
                body: 'Drop your Word document (.docx, up to 10 MB) here or click to choose it. The title, college or office and budget are read from the document and filled in for you.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-details"]',
                title: '2. Check the details',
                body: 'Make sure the title, college or office and proposed budget are right. You can correct anything that was filled in.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-submit"]',
                title: '3. Submit',
                body: 'Read the data privacy notice, then submit. Your proposal goes to a GAD scorer, who accepts it for scoring or returns it with a reason.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-list"]',
                title: 'Your submitted proposals',
                body: 'Every proposal you sent is listed here with its status. A pending proposal can still be withdrawn.',
            },
            {
                route: '/sender',
                target: 'ol[aria-label="Proposal progress"]',
                optional: true,
                title: 'Follow its progress',
                body: 'This line shows where your proposal is: submitted, received by a scorer, accepted, being scored, and returned with results.',
            },
            {
                route: '/sender',
                target: '[data-tour="sender-results"]',
                optional: true,
                title: 'Your results',
                body: "When a proposal is returned you see its score and HGDG rating, the scorer's note, and downloads: the GAD Score Form (Excel) and your proposal with the GAD comment. If it did not pass, submit a revision.",
            },
            {
                target: bell,
                title: 'Notifications',
                body: 'You are told here when your proposal is accepted, not accepted or returned with results.',
            },
            {
                target: account,
                title: 'Your account',
                body: 'Open this menu for Settings: your profile, password and appearance, and Walkthrough to see this tour again.',
            },
        ],
    },

    scorer: {
        title: 'GAD scorer tour',
        description: 'Reviewing new proposals, scoring them and returning results.',
        home: '/scoring',
        steps: [
            {
                title: 'Welcome, GAD scorer',
                body: 'Proposals from proponents come to you to review and score with the HGDG Project Design checklist. This tour walks you through the steps. You can start it again any time from Settings → Walkthrough.',
            },
            {
                target: nav('/scoring/proposals'),
                title: 'Proposals',
                body: 'New proposals arrive here first. Review each one, then accept it for scoring or reject it with a reason so the proponent can fix it.',
            },
            {
                route: '/scoring/proposals',
                target: 'ol[aria-label="Review stages"]',
                title: 'Review stages',
                body: 'Pending, accepted, now scoring, scored, finished and rejected. Click a stage to jump to its proposals.',
            },
            {
                route: '/scoring/proposals',
                target: '#stage-pending',
                title: 'Waiting for your answer',
                body: 'Open a pending proposal with Review to read it, then accept or reject it. Rejecting asks for one of the ready-made reasons and an optional note.',
            },
            {
                route: '/scoring/proposals',
                target: '[data-tour="inbox-transfer"]',
                optional: true,
                title: 'Share the work (main scorer)',
                body: 'As the main scorer you can pass proposals, one or many at once, to other scorers. They score them and send them back to you to return.',
            },
            {
                route: '/scoring',
                target: '[data-tour="toscore-list"]',
                title: 'To score',
                body: 'Accepted proposals wait here. Open one to start scoring. The first time, a short tour of the scoring page explains each part.',
            },
            {
                target: nav('/scoring/team'),
                optional: true,
                title: 'Team review',
                body: 'Follow the proposals you passed to other scorers, and review what they scored before you return them.',
            },
            {
                target: nav('/scoring/history'),
                title: 'Scored proposals',
                body: 'Proposals you returned, with their scores, results and files.',
            },
            {
                target: nav('/scoring/deleted'),
                title: 'Recently deleted',
                body: 'Proposals you removed from your lists. Restore one if you deleted it by mistake.',
            },
            {
                target: bell,
                title: 'Notifications',
                body: 'New proposals, proposals sent back by other scorers, and other updates appear here.',
            },
            {
                target: account,
                title: 'Your account',
                body: 'Settings has your profile, password and appearance, and Walkthrough to see this tour or the scoring page tour again.',
            },
        ],
    },

    'scoring-page': {
        title: 'Scoring page tour',
        description: 'Each part of the page where you score a proposal.',
        home: null,
        steps: [
            {
                target: '[data-tour="score-summary"]',
                title: 'Running score',
                body: 'The total out of 20, how many items are scored, and the HGDG rating so far. It updates with every click.',
            },
            {
                target: 'section[aria-label="Proposal document"]',
                title: 'The proposal',
                body: 'Read the document as it looks, by sections, or line by line. Section numbers match the evidence the WGAD Assistant cites.',
            },
            {
                target: '[data-tour="score-ai"]',
                title: 'WGAD Assistant',
                body: 'Ask the AI to suggest a score, an explanation and a recommendation for every item. Its suggestions are advice only: nothing counts until you accept or change it.',
            },
            {
                target: '[data-tour="score-overview"]',
                title: 'Criteria overview',
                body: 'Each item is coloured by status. Click a number to jump to that item.',
            },
            {
                target: 'article[id^="criterion-"]',
                title: 'Score each item',
                body: 'Accept the AI score or choose another allowed score, and add a comment if needed. Everything is saved as you click.',
            },
            {
                target: '[data-tour="score-actions"]',
                title: 'Finish and return',
                body: 'When every item is scored, click Finished to return the proposal. The proponent gets your note, the GAD Score Form (Excel) and their proposal with the GAD comment. If another scorer passed it to you, you submit it back to them instead.',
            },
        ],
    },

    admin: {
        title: 'Administrator tour',
        description: 'Monitoring the evaluation and managing users, the checklist and settings.',
        home: '/admin',
        steps: [
            {
                title: 'Welcome, administrator',
                body: 'You monitor the evaluation and manage the system; the scoring itself is done by the GAD scorers. This tour shows each part. You can start it again any time from Settings → Walkthrough.',
            },
            {
                route: '/admin',
                target: '[data-tour="admin-kpis"]',
                title: 'Dashboard',
                body: 'Proposals waiting, being scored and finished, the average score, budgets and turnaround. Click a card to open that list.',
            },
            {
                route: '/admin/proposals',
                target: '[data-tour="admin-proposals"]',
                title: 'Proposals',
                body: 'Every proposal with its status and progress line. Filter by status or college, export to CSV, or assign a scorer directly when needed.',
            },
            {
                target: nav('/admin/files'),
                title: 'File Manager',
                body: 'Every proposal file organised by year, college or office and proposal: the submitted documents, GAD Score Forms and reviewed proposals. Download a whole folder as ZIP.',
            },
            {
                target: nav('/admin/users'),
                title: 'Users',
                body: 'Approve new accounts, add users (they receive a one-time password by e-mail), change roles, and deactivate or delete accounts.',
            },
            {
                target: nav('/admin/offices'),
                title: 'Colleges & Offices',
                body: 'The colleges and offices proponents choose from when they register and submit.',
            },
            {
                target: nav('/admin/questions'),
                title: 'GAD Checklist',
                body: 'The HGDG Project Design items and their allowed scores. Edit an item or reload the checklist from the Excel template.',
            },
            {
                target: nav('/admin/audit-logs'),
                title: 'Audit Logs',
                body: 'Who did what and when: sign-ins, submissions, scoring and changes. Filter it, print a report or export it as CSV.',
            },
            {
                target: nav('/admin/error-logs'),
                title: 'Error Logs',
                body: 'Server errors with where they happened and who was affected. Mark them resolved once fixed.',
            },
            {
                target: nav('/admin/recycle-bin'),
                title: 'Recycle Bin',
                body: 'Deleted accounts, proposals and colleges or offices. Restore anything removed by mistake.',
            },
            {
                route: '/admin/settings',
                target: '[data-tour="settings-evaluation"]',
                title: 'Settings: evaluation',
                body: 'Turn automatic assignment on or off, choose the main scorer, limit the active scorers, and switch the WGAD Assistant on or off.',
            },
            {
                route: '/admin/settings',
                target: '[data-tour="settings-security"]',
                title: 'Settings: sign-in security',
                body: 'Account lockout after wrong passwords, and two-factor sign-in with a code sent by e-mail.',
            },
            {
                route: '/admin/settings',
                target: '[data-tour="settings-walkthrough"]',
                title: 'Settings: walkthrough',
                body: 'Choose whether these tours start by themselves for new users. Anyone can start them again from their own Settings → Walkthrough.',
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
    return role === 'scorer' ? ['scorer', 'scoring-page'] : [MAIN_TOUR[role]];
}

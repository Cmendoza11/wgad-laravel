import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import { setAppInfo } from '@/hooks/use-app-info';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { Compass, LoaderCircle, Settings2, ShieldCheck } from 'lucide-react';
import { type FormEventHandler } from 'react';

type SystemSettings = {
    institution_name: string;
    campus_name: string;
    office_name: string;
    max_active_scorers: number;
    auto_assign_scorer: boolean;
    /** User id of the main scorer, 0 = none. */
    main_scorer_id: number;
    ai_enabled: boolean;
    login_lockout_enabled: boolean;
    login_max_attempts: number;
    login_lockout_minutes: number;
    two_factor_enabled: boolean;
    /** Guided tours start by themselves on a user's first sign-in. */
    walkthrough_enabled: boolean;
};

interface SettingsData {
    settings: SystemSettings;
    aiAvailable: boolean;
    aiLocal: boolean;
    aiProvider: string;
    activeScorers: number;
    scorers: { id: number; name: string; email: string }[];
    mailDelivers: boolean;
}

export default function SettingsPage() {
    const { data, error, reload } = useApi<SettingsData>('/admin/settings');

    return (
        <AppLayout breadcrumbs={[{ title: 'Settings', href: '/admin/settings' }]}>
            <Head title="System settings" />
            {!data ? <PageState error={error} onRetry={() => reload()} /> : <SettingsForm {...data} />}
        </AppLayout>
    );
}

function SettingsForm({ settings, aiAvailable, aiLocal, aiProvider, activeScorers, scorers, mailDelivers }: SettingsData) {
    const { success } = useFlash();
    const confirm = useConfirm();
    const form = useForm<SystemSettings>(settings);

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        const ok = await confirm({
            title: 'Save the system settings?',
            description: 'The changes apply to every user right away: scoring, sign-in security, AI and the names shown on reports.',
            confirmLabel: 'Save settings',
        });
        if (!ok) return;
        form.put<{ message: string; settings: SystemSettings }>('/admin/settings', {
            onSuccess: (res) => {
                success(res.data.message);
                setAppInfo({
                    institution: res.data.settings.institution_name,
                    campus: res.data.settings.campus_name,
                    office: res.data.settings.office_name,
                });
            },
        });
    };

    return (
        <form onSubmit={submit} className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-6 p-4 md:p-6">
            <PageHeader eyebrow="System" title="Settings" description="Institution details and how GAD proposals are evaluated." />
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Settings2 className="size-5" /> Institution
                    </CardTitle>
                    <CardDescription>Shown on the login page, the menu, printed reports and e-mails.</CardDescription>
                </CardHeader>
                <CardContent className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="institution_name">University</Label>
                        <Input
                            id="institution_name"
                            value={form.data.institution_name}
                            onChange={(e) => form.setData('institution_name', e.target.value)}
                            required
                            maxLength={150}
                        />
                        <InputError message={form.errors.institution_name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="campus_name">Campus</Label>
                        <Input
                            id="campus_name"
                            value={form.data.campus_name}
                            onChange={(e) => form.setData('campus_name', e.target.value)}
                            required
                            maxLength={150}
                        />
                        <InputError message={form.errors.campus_name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="office_name">GAD office</Label>
                        <Input
                            id="office_name"
                            value={form.data.office_name}
                            onChange={(e) => form.setData('office_name', e.target.value)}
                            required
                            maxLength={150}
                        />
                        <InputError message={form.errors.office_name} />
                    </div>
                </CardContent>
            </Card>

            <Card data-tour="settings-evaluation">
                <CardHeader>
                    <CardTitle>Evaluation</CardTitle>
                    <CardDescription>How proposals are scored.</CardDescription>
                </CardHeader>
                <CardContent className="grid gap-5">
                    <div className="grid gap-2 sm:w-64">
                        <Label htmlFor="max_active_scorers">Maximum active GAD scorers</Label>
                        <Input
                            id="max_active_scorers"
                            type="number"
                            min={1}
                            max={100}
                            value={form.data.max_active_scorers}
                            onChange={(e) => form.setData('max_active_scorers', Number(e.target.value))}
                            required
                        />
                        <p className="text-muted-foreground text-xs">Currently active: {activeScorers}. Checked when an account is approved.</p>
                        <InputError message={form.errors.max_active_scorers} />
                    </div>

                    <div className="grid gap-2 sm:w-96">
                        <Label htmlFor="main_scorer_id">Main scorer</Label>
                        <select
                            id="main_scorer_id"
                            className="native-select"
                            value={form.data.main_scorer_id}
                            onChange={(e) => form.setData('main_scorer_id', Number(e.target.value))}
                        >
                            <option value={0}>None: spread new proposals across scorers</option>
                            {scorers.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name} ({s.email})
                                </option>
                            ))}
                        </select>
                        <p className="text-muted-foreground text-xs">
                            Every new proposal goes to the main scorer first. Only they pass proposals to other scorers for help (one at a time or in
                            a batch), and they review and return the proposals a helper scored.
                        </p>
                        <InputError message={form.errors.main_scorer_id} />
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="auto_assign_scorer"
                                checked={form.data.auto_assign_scorer}
                                onCheckedChange={(v) => form.setData('auto_assign_scorer', v === true)}
                                className="mt-0.5"
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="auto_assign_scorer">Assign new proposals automatically</Label>
                                <p className="text-muted-foreground text-xs">
                                    A proposal goes straight to a scorer's "To score" list as soon as the proponent submits it: a revision to the
                                    scorer of the previous round, a new proposal to the active scorer with the fewest proposals to score. Turn this
                                    off to assign every proposal yourself under Proposals.
                                </p>
                            </div>
                        </div>
                        <InputError message={form.errors.auto_assign_scorer} />
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="ai_enabled"
                                checked={form.data.ai_enabled}
                                onCheckedChange={(v) => form.setData('ai_enabled', v === true)}
                                className="mt-0.5"
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="ai_enabled">AI-assisted scoring</Label>
                                <p className="text-muted-foreground text-xs">
                                    When a scorer is assigned, the AI (
                                    {aiLocal ? 'a local model on this server' : `${aiProvider}, an outside service`}) suggests a score, analysis and
                                    recommendation for every checklist item. Scorers accept or override each suggestion; only their final scores
                                    count. Turn this off to score manually only.
                                </p>
                            </div>
                        </div>
                        {!aiAvailable && (
                            <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                AI scoring is not available on this server: in the backend .env file, set WGAD_AI_PROVIDER=gemini and WGAD_AI_API_KEY
                                (free key from Google AI Studio), ANTHROPIC_API_KEY (Claude) or WGAD_AI_PROVIDER=ollama (local model), and
                                WGAD_AI_ENABLED=true. This switch takes effect once it is.
                            </p>
                        )}
                        <InputError message={form.errors.ai_enabled} />
                    </div>
                </CardContent>
            </Card>

            <Card data-tour="settings-security">
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <ShieldCheck className="size-5" /> Login security
                    </CardTitle>
                    <CardDescription>Protects accounts from password guessing (brute-force attacks).</CardDescription>
                </CardHeader>
                <CardContent className="grid gap-5">
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="login_lockout_enabled"
                            checked={form.data.login_lockout_enabled}
                            onCheckedChange={(v) => form.setData('login_lockout_enabled', v === true)}
                            className="mt-0.5"
                        />
                        <div className="grid gap-1">
                            <Label htmlFor="login_lockout_enabled">Lock sign-in after wrong passwords</Label>
                            <p className="text-muted-foreground text-xs">
                                {form.data.login_lockout_enabled
                                    ? `After ${form.data.login_max_attempts || '?'} wrong passwords, that account cannot sign in from the same device for ${form.data.login_lockout_minutes || '?'} minute${form.data.login_lockout_minutes === 1 ? '' : 's'}, even with the right password.`
                                    : 'Wrong passwords never lock an account.'}
                            </p>
                        </div>
                    </div>
                    <InputError message={form.errors.login_lockout_enabled} />

                    {!form.data.login_lockout_enabled && (
                        <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                            Accounts are easier to break into while this is off. Turning it off also unlocks accounts that are locked now. Basic flood
                            protection stays on: at most 20 sign-in attempts a minute from one address and 10 a minute for one account.
                        </p>
                    )}

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="login_max_attempts">Wrong passwords before locking</Label>
                            <Input
                                id="login_max_attempts"
                                type="number"
                                min={2}
                                max={10}
                                value={form.data.login_max_attempts}
                                onChange={(e) => form.setData('login_max_attempts', Number(e.target.value))}
                                disabled={!form.data.login_lockout_enabled}
                                required
                            />
                            <p className="text-muted-foreground text-xs">2 to 10 attempts.</p>
                            <InputError message={form.errors.login_max_attempts} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="login_lockout_minutes">Lock duration (minutes)</Label>
                            <Input
                                id="login_lockout_minutes"
                                type="number"
                                min={1}
                                max={60}
                                value={form.data.login_lockout_minutes}
                                onChange={(e) => form.setData('login_lockout_minutes', Number(e.target.value))}
                                disabled={!form.data.login_lockout_enabled}
                                required
                            />
                            <p className="text-muted-foreground text-xs">1 to 60 minutes.</p>
                            <InputError message={form.errors.login_lockout_minutes} />
                        </div>
                    </div>

                    <div className="grid gap-2 border-t pt-5">
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="two_factor_enabled"
                                checked={form.data.two_factor_enabled}
                                onCheckedChange={(v) => form.setData('two_factor_enabled', v === true)}
                                className="mt-0.5"
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="two_factor_enabled">Two-factor sign-in (code by e-mail)</Label>
                                <p className="text-muted-foreground text-xs">
                                    After the password, everyone must also enter a 6-digit code sent to their e-mail. A stolen password alone is no
                                    longer enough to sign in. Codes expire after 10 minutes and allow 5 tries.
                                </p>
                            </div>
                        </div>
                        {form.data.two_factor_enabled && !mailDelivers && (
                            <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                E-mail is not set up on this server (MAIL_MAILER=log), so codes are not delivered: they are written to
                                backend/storage/logs/laravel.log. Set up MAIL_* in the backend .env file before using this for real.
                            </p>
                        )}
                        <InputError message={form.errors.two_factor_enabled} />
                    </div>
                </CardContent>
            </Card>

            <Card data-tour="settings-walkthrough">
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Compass className="size-4" /> Walkthrough
                    </CardTitle>
                    <CardDescription>Guided tours that show proponents, GAD scorers and administrators how to use the system.</CardDescription>
                </CardHeader>
                <CardContent className="grid gap-2">
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="walkthrough_enabled"
                            checked={form.data.walkthrough_enabled}
                            onCheckedChange={(v) => form.setData('walkthrough_enabled', v === true)}
                            className="mt-0.5"
                        />
                        <div className="grid gap-1">
                            <Label htmlFor="walkthrough_enabled">Start the tour by itself on a user's first sign-in</Label>
                            <p className="text-muted-foreground text-xs">
                                Each role gets its own tour, and GAD scorers also get one the first time they open the scoring page. Whether this is
                                on or off, anyone can start the tours again from their own Settings → Walkthrough.
                            </p>
                        </div>
                    </div>
                    <InputError message={form.errors.walkthrough_enabled} />
                </CardContent>
            </Card>

            <InputError message={form.errors.form} />
            <div className="flex justify-end">
                <Button type="submit" disabled={form.processing}>
                    {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                    Save settings
                </Button>
            </div>
        </form>
    );
}

import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import { setAppInfo } from '@/hooks/use-app-info';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { LoaderCircle, Settings2 } from 'lucide-react';
import { type FormEventHandler } from 'react';

type SystemSettings = {
    institution_name: string;
    campus_name: string;
    office_name: string;
    max_active_scorers: number;
    ai_enabled: boolean;
};

interface SettingsData {
    settings: SystemSettings;
    aiAvailable: boolean;
    aiLocal: boolean;
    activeScorers: number;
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

function SettingsForm({ settings, aiAvailable, aiLocal, activeScorers }: SettingsData) {
    const { success } = useFlash();
    const form = useForm<SystemSettings>(settings);

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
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

            <Card>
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
                                    When a scorer is assigned, the AI ({aiLocal ? 'a local model on this server' : 'Claude, an outside service'})
                                    suggests a score, analysis and recommendation for every checklist item. Scorers accept or override each
                                    suggestion; only their final scores count. Turn this off to score manually only.
                                </p>
                            </div>
                        </div>
                        {!aiAvailable && (
                            <p className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                AI scoring is not available on this server: in the backend .env file, set ANTHROPIC_API_KEY (Claude) or
                                WGAD_AI_PROVIDER=ollama (local model), and WGAD_AI_ENABLED=true. This switch takes effect once it is.
                            </p>
                        )}
                        <InputError message={form.errors.ai_enabled} />
                    </div>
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

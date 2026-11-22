import { Head } from '@/components/head';
import HeadingSmall from '@/components/heading-small';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth';
import { useFlash } from '@/contexts/flash';
import { useWalkthrough } from '@/contexts/walkthrough';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { api, errorMessage } from '@/lib/api';
import { TOURS, toursForRole, type TourId } from '@/lib/tours';
import { type BreadcrumbItem } from '@/types';
import { CheckCircle2, Compass, PlayCircle, RotateCcw } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Walkthrough', href: '/settings/walkthrough' }];

/**
 * Settings → Walkthrough: start any of the role's guided tours again, or have them all start by themselves again.
 */
export default function Walkthrough() {
    const { user, setUser } = useAuth();
    const { start, startNextTime } = useWalkthrough();
    const { success, error } = useFlash();
    const [busy, setBusy] = useState(false);

    if (!user) return null;
    const walkthrough = (user.walkthrough as { completed?: string[]; auto_start?: boolean } | undefined) ?? {};
    const completed = walkthrough.completed ?? [];
    const tours = toursForRole(user.role);

    /** Forget that the tours were seen, on the server and on screen, so they start by themselves again. */
    const reset = async (tour?: TourId): Promise<boolean> => {
        setBusy(true);
        try {
            const res = await api.delete<{ completed: string[] }>('/walkthrough', { params: tour ? { tour } : {} });
            setUser({ ...user, walkthrough: { ...walkthrough, completed: res.data.completed } });
            return true;
        } catch (e) {
            error(errorMessage(e));
            return false;
        } finally {
            setBusy(false);
        }
    };

    const run = async (tour: TourId) => {
        if (TOURS[tour].home) {
            start(tour);
            return;
        }
        // The scoring page tour needs a proposal on screen: it starts on the next one the scorer opens.
        if (await reset(tour)) {
            startNextTime(tour);
            success('The scoring page tour starts the next time you open a proposal to score.');
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Walkthrough" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="Walkthrough"
                        description="Guided tours of WGAD Flow. Start one again whenever you need a refresher on where things are and how they work."
                    />

                    <ul className="divide-y rounded-lg border">
                        {tours.map((id) => {
                            const tour = TOURS[id];
                            const seen = completed.includes(id);
                            return (
                                <li key={id} className="flex flex-wrap items-center gap-3 p-4">
                                    <span className="bg-primary/10 text-primary flex size-9 shrink-0 items-center justify-center rounded-full">
                                        <Compass className="size-4" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="font-medium">{tour.title}</p>
                                        <p className="text-muted-foreground text-sm">
                                            {tour.description} {tour.steps.length} steps.
                                        </p>
                                        {seen && (
                                            <p className="mt-1 inline-flex items-center gap-1 text-xs text-emerald-700 dark:text-emerald-400">
                                                <CheckCircle2 className="size-3.5" /> Already seen
                                            </p>
                                        )}
                                    </div>
                                    <Button size="sm" onClick={() => run(id)} disabled={busy}>
                                        <PlayCircle className="size-4" /> {tour.home ? 'Start tour' : 'Show on my next proposal'}
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>

                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed p-4">
                        <p className="text-muted-foreground text-sm">
                            Show every tour again by itself, as on your first sign-in
                            {walkthrough.auto_start === false && ' (the administrator has turned automatic tours off, so use Start tour instead)'}.
                        </p>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={busy || completed.length === 0}
                            onClick={async () => {
                                if (await reset()) success('The tours will show again.');
                            }}
                        >
                            <RotateCcw className="size-4" /> Show all tours again
                        </Button>
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}

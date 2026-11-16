import AppLogoIcon from '@/components/app-logo-icon';
import ThemeToggle from '@/components/theme-toggle';
import { useAppInfo } from '@/hooks/use-app-info';
import { BrainCircuit, ClipboardCheck, ShieldCheck } from 'lucide-react';
import { Link } from 'react-router';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

const highlights = [
    { icon: ClipboardCheck, title: 'HGDG Project Design checklist', text: 'Every proposal is scored item by item against the PCW checklist.' },
    { icon: BrainCircuit, title: 'AI-assisted, evaluator-decided', text: 'AI suggests a score with evidence; the GAD scorer makes the final call.' },
    { icon: ShieldCheck, title: 'Secure and accountable', text: 'Role-based access, a full audit trail and RA 10173 data privacy.' },
];

export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    const { institution, campus, office } = useAppInfo();

    return (
        <div className="bg-background grid min-h-svh lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]">
            {/* Brand panel (large screens) */}
            <aside className="relative hidden overflow-hidden bg-[hsl(252,38%,11%)] p-10 text-white lg:flex lg:flex-col xl:p-14">
                <div
                    aria-hidden
                    className="pointer-events-none absolute inset-0 bg-[radial-gradient(60rem_40rem_at_-10%_-10%,rgb(139_92_246/0.45),transparent_60%),radial-gradient(40rem_30rem_at_110%_110%,rgb(79_70_229/0.45),transparent_60%)]"
                />
                <div
                    aria-hidden
                    className="pointer-events-none absolute inset-0 [background-image:linear-gradient(to_right,white_1px,transparent_1px),linear-gradient(to_bottom,white_1px,transparent_1px)] [background-size:48px_48px] opacity-[0.07]"
                />

                <Link to="/" className="relative flex items-center gap-3">
                    <AppLogoIcon className="size-10" />
                    <div className="leading-tight">
                        <p className="font-semibold tracking-tight">WGAD Scoring System</p>
                        <p className="text-sm text-white/65">{office}</p>
                    </div>
                </Link>

                <div className="relative my-auto max-w-lg py-12">
                    <p className="text-xs font-semibold tracking-widest text-violet-300 uppercase">
                        {institution} · {campus}
                    </p>
                    <h2 className="mt-4 text-4xl leading-tight font-semibold tracking-tight text-balance xl:text-[2.75rem]">
                        Gender-responsive projects, evaluated with rigor.
                    </h2>
                    <p className="mt-4 text-base text-white/70">
                        Submit, score and return project proposals using the Harmonized GAD Guidelines, all in one place.
                    </p>

                    <ul className="mt-10 grid gap-5">
                        {highlights.map(({ icon: Icon, title: heading, text }) => (
                            <li key={heading} className="flex gap-4">
                                <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-white/10 ring-1 ring-white/15 ring-inset">
                                    <Icon className="size-5 text-violet-200" aria-hidden />
                                </span>
                                <div>
                                    <p className="font-medium">{heading}</p>
                                    <p className="text-sm text-white/60">{text}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>

                <p className="relative text-xs text-white/45">
                    © {new Date().getFullYear()} {institution} – {campus}. For authorised use of the GAD office, scorers and proponents.
                </p>
            </aside>

            {/* Form */}
            <main className="relative flex flex-col items-center justify-center px-4 py-10 sm:px-8">
                <ThemeToggle className="absolute top-4 right-4 sm:top-6 sm:right-6" />
                <div className="w-full max-w-sm">
                    <div className="mb-8 flex flex-col gap-6">
                        <Link to="/" className="flex items-center gap-3 lg:hidden">
                            <AppLogoIcon className="size-10" />
                            <div className="leading-tight">
                                <p className="text-sm font-semibold">
                                    {institution} · {campus}
                                </p>
                                <p className="text-muted-foreground text-xs">{office}</p>
                            </div>
                        </Link>

                        <div className="space-y-1.5">
                            <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
                            <p className="text-muted-foreground text-sm">{description}</p>
                        </div>
                    </div>
                    {children}
                </div>
            </main>
        </div>
    );
}

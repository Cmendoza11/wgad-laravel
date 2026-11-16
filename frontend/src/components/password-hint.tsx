import { PASSWORD_RULES } from '@/lib/password-rules';
import { cn } from '@/lib/utils';
import { Check, X } from 'lucide-react';

const STRENGTH = [
    { label: 'Too weak', bar: 'bg-red-500', text: 'text-red-600 dark:text-red-400' },
    { label: 'Weak', bar: 'bg-orange-500', text: 'text-orange-600 dark:text-orange-400' },
    { label: 'Fair', bar: 'bg-amber-500', text: 'text-amber-600 dark:text-amber-400' },
    { label: 'Strong', bar: 'bg-green-600', text: 'text-green-700 dark:text-green-400' },
];

/** Which STRENGTH step a password reaches: "Strong" only once every rule passes. */
function strengthOf(passed: number): number {
    if (passed === PASSWORD_RULES.length) return 3;
    if (passed >= PASSWORD_RULES.length - 1) return 2;
    return passed >= 2 ? 1 : 0;
}

type Props = {
    password: string;
    /** The confirmation field's value; the match line shows once the user starts typing it. */
    confirmation?: string;
    id?: string;
};

/**
 * Live checklist of the password rules the server enforces (Password::defaults() and password history),
 * shown under new-password fields. Each rule turns green as it is met.
 */
export default function PasswordHint({ password, confirmation, id }: Props) {
    const results = PASSWORD_RULES.map((rule) => ({ ...rule, ok: rule.test(password) }));
    const passed = results.filter((r) => r.ok).length;
    const strength = STRENGTH[strengthOf(passed)];
    const started = password.length > 0;

    return (
        <div id={id} className="space-y-2 text-xs">
            {started && (
                <div className="flex items-center gap-2">
                    <div className="flex flex-1 gap-1" aria-hidden="true">
                        {STRENGTH.map((step, i) => (
                            <div key={step.label} className={cn('h-1.5 flex-1 rounded-full', i <= strengthOf(passed) ? strength.bar : 'bg-muted')} />
                        ))}
                    </div>
                    <span className={cn('w-16 text-right font-medium', strength.text)}>{strength.label}</span>
                </div>
            )}

            <ul className="grid gap-1 sm:grid-cols-2" aria-live="polite">
                {results.map((rule) => (
                    <li
                        key={rule.id}
                        className={cn('flex items-center gap-1.5', rule.ok ? 'text-green-700 dark:text-green-400' : 'text-muted-foreground')}
                    >
                        {rule.ok ? (
                            <Check className="size-3.5 shrink-0" aria-hidden="true" />
                        ) : (
                            <X className="size-3.5 shrink-0" aria-hidden="true" />
                        )}
                        <span>
                            {rule.label}
                            <span className="sr-only">{rule.ok ? ' (met)' : ' (not met)'}</span>
                        </span>
                    </li>
                ))}
                {confirmation !== undefined && confirmation.length > 0 && (
                    <li
                        className={cn(
                            'flex items-center gap-1.5',
                            confirmation === password ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400',
                        )}
                    >
                        {confirmation === password ? (
                            <Check className="size-3.5 shrink-0" aria-hidden="true" />
                        ) : (
                            <X className="size-3.5 shrink-0" aria-hidden="true" />
                        )}
                        <span>{confirmation === password ? 'Passwords match' : 'Passwords do not match'}</span>
                    </li>
                )}
            </ul>

            <p className="text-muted-foreground">
                Passwords found in known data breaches, or the same as your current or last 5 passwords, are not accepted.
            </p>
        </div>
    );
}

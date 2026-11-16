/**
 * Client-side mirror of the server's Password::defaults() (AppServiceProvider): min(10)->letters()->mixedCase()
 * ->numbers()->symbols()->uncompromised(). The patterns are Laravel's own, so the checklist and the server agree.
 * The server stays the authority: the breach lookup and password history can only be checked there.
 */
export const PASSWORD_MIN_LENGTH = 10;

export type PasswordRule = { id: string; label: string; test: (password: string) => boolean };

export const PASSWORD_RULES: PasswordRule[] = [
    // Laravel counts characters with mb_strlen, so count code points, not UTF-16 units.
    { id: 'min', label: `At least ${PASSWORD_MIN_LENGTH} characters`, test: (p) => [...p].length >= PASSWORD_MIN_LENGTH },
    { id: 'letters', label: 'At least one letter', test: (p) => /\p{L}/u.test(p) },
    { id: 'mixedCase', label: 'Upper- and lowercase letters', test: (p) => /\p{Lu}/u.test(p) && /\p{Ll}/u.test(p) },
    { id: 'numbers', label: 'At least one number', test: (p) => /\p{N}/u.test(p) },
    { id: 'symbols', label: 'At least one symbol (# @ ! …)', test: (p) => /\p{Z}|\p{S}|\p{P}/u.test(p) },
];

/** True when every rule the browser can check passes. */
export function meetsPasswordRules(password: string): boolean {
    return PASSWORD_RULES.every((rule) => rule.test(password));
}

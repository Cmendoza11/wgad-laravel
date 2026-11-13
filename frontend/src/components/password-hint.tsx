/** The password rules the server enforces (Password::defaults() and password history), shown under new-password fields. */
export default function PasswordHint() {
    return (
        <p className="text-muted-foreground text-xs">
            At least 10 characters with upper- and lowercase letters, a number and a symbol. Passwords found in known data breaches or used recently
            are not accepted.
        </p>
    );
}

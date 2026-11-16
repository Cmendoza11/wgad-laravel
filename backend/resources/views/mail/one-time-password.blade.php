<x-mail::message>
# Your account is ready, {{ $name }}!

The GAD office approved your account. Sign in with this one-time password, then choose your own password right away.

<x-mail::code label="One-time password" :note="'Works once · expires in '.$hours.' hours'">
{{ $password }}
</x-mail::code>

<x-mail::button :url="$loginUrl">
Sign in to {{ config('app.name') }}
</x-mail::button>

**Your e-mail:** {{ $email }}

<x-mail::notice>
**Keep it private.** The GAD office will never ask for this password. If you did not sign up, you can ignore this e-mail.
</x-mail::notice>
</x-mail::message>

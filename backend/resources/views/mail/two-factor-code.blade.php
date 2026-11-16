<x-mail::message>
# Your sign-in code

Hello {{ $name }}, enter this code on the sign-in page to finish signing in.

<x-mail::code label="Sign-in code" :note="'Expires in '.$minutes.' minutes'">
{{ $code }}
</x-mail::code>

<x-mail::notice>
**Didn't try to sign in?** Someone may know your password. Sign in and change it under Settings → Password right away. Never share this code, not even with the GAD office.
</x-mail::notice>
</x-mail::message>

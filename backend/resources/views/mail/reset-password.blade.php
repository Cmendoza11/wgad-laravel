<x-mail::message>
# Reset your password

Hello {{ $name }}, we received a request to reset the password of your {{ config('app.name') }} account.

<x-mail::button :url="$url">
Choose a new password
</x-mail::button>

This link expires in {{ $minutes }} minutes and works once.

<x-mail::notice>
**Didn't ask for this?** You can ignore this e-mail: your password stays the same.
</x-mail::notice>

<x-slot:subcopy>
If the button does not work, copy this link into your browser: <span class="break-all">[{{ $url }}]({{ $url }})</span>
</x-slot:subcopy>
</x-mail::message>

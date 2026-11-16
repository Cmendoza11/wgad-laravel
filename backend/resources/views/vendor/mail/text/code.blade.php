@props(['label' => 'Your code', 'note' => null])
{{ $label }}: {{ $slot }}
@if ($note)
{{ $note }}
@endif

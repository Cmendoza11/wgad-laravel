@props(['label' => 'Your code', 'note' => null])
<table class="code-box" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="center">
<p class="code-label">{{ $label }}</p>
<p class="code-value">{{ $slot }}</p>
@if ($note)
<p class="code-note">{{ $note }}</p>
@endif
</td>
</tr>
</table>

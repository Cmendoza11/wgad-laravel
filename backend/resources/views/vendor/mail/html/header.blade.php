@props(['url', 'subtitle' => null])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<table cellpadding="0" cellspacing="0" role="presentation" align="center">
<tr>
<td class="brand-mark" width="40" height="40">W</td>
<td class="brand-name">
{!! $slot !!}
@if ($subtitle)
<br><span class="brand-sub">{{ $subtitle }}</span>
@endif
</td>
</tr>
</table>
</a>
</td>
</tr>

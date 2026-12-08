@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if (in_array(trim($slot), ['Laravel', 'MalonStays'], true))
<img src="{{ url('/brand/malon/logos/logo-light.png') }}" width="180" height="28" alt="{{ config('app.name') }}" style="display: block; margin: 0 auto; width: 180px; max-width: 100%; height: auto; border: 0;">
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>

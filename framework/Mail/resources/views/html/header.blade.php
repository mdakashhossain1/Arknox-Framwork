@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
@if (trim($slot) === 'Arknox')
<img src="https://laravel.com/img/notification-logo-v2.1.png" class="logo" alt="Arknox Logo">
@else
{!! $slot !!}
@endif
</a>
</td>
</tr>

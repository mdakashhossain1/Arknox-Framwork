<!DOCTYPE html>
<html><head><title>{{ config('app.name') }}</title></head>
<body>
<ul>
@foreach ($items as $item)
    <li class="{{ $loop->even ? 'even' : 'odd' }}">Item {{ $item }} — {{ str_repeat('x', $item % 7) }}</li>
@endforeach
</ul>
@if (count($items) > 3)
<p>{{ $title }} & more</p>
@endif
<form method="POST">@csrf</form>
</body></html>

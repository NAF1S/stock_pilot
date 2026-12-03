<x-mail::message>
# {{ $heading }}

{{ $intro }}

@if(! empty($rows))
@foreach($rows as $row)
- {{ $row['label'] }}: **{{ $row['value'] }}**
@endforeach
@endif

@if($url)
<x-mail::button :url="$url">
{{ $actionLabel }}
</x-mail::button>
@endif

You are receiving this because your business uses the StockPilot supply network.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>

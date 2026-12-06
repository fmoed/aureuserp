<x-mail::layout>
<x-slot:header>
<x-mail::header :url="$headerUrl">
@if (filled($companyLogo))
<img src="{{ $companyLogo }}" class="logo" alt="{{ $companyName }}" style="max-height: 52px; height: auto; width: auto; max-width: 220px; border: 0; margin: 0 auto;">
@else
{{ $companyName }}
@endif
</x-mail::header>
</x-slot:header>

# {{ $greeting }}

{{ $body }}

@if (filled($actionUrl))
<x-mail::button :url="$actionUrl">
{{ $actionText }}
</x-mail::button>
@endif

{{ $companyName }}

@if (filled($actionUrl))
<x-slot:subcopy>
<x-mail::subcopy>
{{ $actionText }}: [{{ $actionUrl }}]({{ $actionUrl }})
</x-mail::subcopy>
</x-slot:subcopy>
@endif

<x-slot:footer>
<x-mail::footer>
© {{ date('Y') }} {{ $companyName }}. {{ __('All rights reserved.') }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>

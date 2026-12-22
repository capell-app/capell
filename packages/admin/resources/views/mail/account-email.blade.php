<x-mail::layout :title="$siteName">
<x-slot:header>
<x-mail::header :url="$siteUrl">
{{ $siteName }}
</x-mail::header>
</x-slot:header>

# {{ $greeting }}

@foreach ($introLines as $line)
{{ $line }}

@endforeach

<x-mail::button :url="$actionUrl" color="primary">
{{ $actionText }}
</x-mail::button>

@foreach ($outroLines as $line)
{{ $line }}

@endforeach

{{ $signOff }}

<x-slot:subcopy>
<x-mail::subcopy>
{{ __('capell-admin::account_emails.button_help') }} <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-mail::subcopy>
</x-slot:subcopy>

<x-slot:footer>
<x-mail::footer>
{{ $signOff }}
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>

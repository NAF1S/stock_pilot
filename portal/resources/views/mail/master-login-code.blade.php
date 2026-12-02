<x-mail::message>
# Master sign-in code

Enter this code to finish signing in to the StockPilot master panel.

<x-mail::panel>
{{ $code }}
</x-mail::panel>

This code expires in **{{ $expiresMinutes }} minutes** and can only be used once.

If you did not start this sign-in, someone has your master password. Change it immediately.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>

<x-mail::message>
# Reset your master password

A password reset was requested for the StockPilot master panel.

<x-mail::panel>
{{ $code }}
</x-mail::panel>

Enter this code in the reset screen, then choose a new password. It expires in
**{{ $expiresMinutes }} minutes** and can only be used once.

If you did not request this, no action is needed — your password will not change.
If you keep receiving these, someone knows your master email address and is trying
to reset the password; review server access immediately.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>

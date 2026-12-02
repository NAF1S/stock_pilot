<x-mail::message>
# Master password changed

The master admin password for {{ config('app.name') }} was changed on
**{{ $changedAt }}**@if ($ip) from IP **{{ $ip }}**@endif.

All master sessions were signed out as part of the change.

If you made this change, you can ignore this email.

**If you did not make this change**, your account is compromised. On the server, run:

```
php artisan master:provision --password='a-new-strong-password'
```

That resets the password directly from the command line and does not depend on
email working.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>

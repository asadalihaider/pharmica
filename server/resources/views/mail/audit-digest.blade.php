Audit digest for {{ $storeName }}

Each line is one day's fingerprint of the audit log and the bills the counters sent. Keep this email.
If the log is ever changed later, the fingerprint worked out again will not match the one here.

@foreach ($days as $day)
{{ $day['date'] }}  {{ $day['hash'] }}
  {{ $day['audit_count'] }} audit events, {{ $day['inbox_count'] }} counter documents, {{ $day['support_sessions'] }} Netrex support sign-ins
@endforeach

PharmicaPro

@if ($activity !== null)
Activity summary for {{ $storeName }}

Sales: {{ $activity['sales'] }} ({{ \App\Mail\AuditDigest::rupees($activity['sales_paisa']) }})
Returns and exchanges: {{ $activity['returns'] }}
Voided bills: {{ $activity['voids'] }}
Cancelled bills: {{ $activity['cancellations'] }}
Wrong PINs: {{ $activity['wrong_pins'] }}
Failed sign-ins: {{ $activity['failed_sign_ins'] }}
Other refused actions: {{ $activity['other_refusals'] }}
Stock documents entered in the back office: {{ $activity['stock_documents'] }}
Store setting changes: {{ $activity['setting_changes'] }}
Users added: {{ $activity['users_added'] }}, disabled: {{ $activity['users_disabled'] }}
Netrex support access given: {{ $activity['support_grants'] }}

@else
Data fingerprints for {{ $storeName }}

@endif
Items sold by name only, not in the catalog: {{ $nameOnlyItems }}@if ($nameOnlyItems > 0) (see New items sold in the back office)@endif


Each line below is one day's fingerprint of your store's records. Keep this email.
If those records were ever changed later, the fingerprint worked out again would not match the one here.

@foreach ($days as $day)
{{ $day['date'] }}  {{ $day['hash'] }}
@endforeach

PharmicaPro

{{ $appName }} monitoring (REC-5). First response for each alert: docs/runbook-operations.md, "Alerts".
@if ($started !== [])

New failures:
@foreach ($started as $key => $message)
- [{{ $key }}] {{ $message }}
@endforeach
@endif
@if ($ongoing !== [])

Still failing:
@foreach ($ongoing as $key => $message)
- [{{ $key }}] {{ $message }}
@endforeach
@endif
@if ($cleared !== [])

Cleared:
@foreach ($cleared as $key => $message)
- [{{ $key }}] {{ $message }}
@endforeach
@endif

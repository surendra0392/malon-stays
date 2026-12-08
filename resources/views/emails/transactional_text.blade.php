MalonStays — Space for Every Story.
=========================================

{{ $title }}

{{ $body }}

@if (!empty($details))
-----------------------------------------
@foreach ($details as $label => $val)
{{ $label }}: {{ $val }}
@endforeach
-----------------------------------------
@endif

@if (!empty($actionUrl))
View details: {{ $actionUrl }}
@endif

=========================================
MalonStays
{{ config('malon.contact.address', 'India') }}
Grievance Redressal Cell: {{ config('malon.customer_protection.grievance_officer.email', 'grievance@malonstays.com') }} | Support: {{ config('malon.contact.email', 'support@malonstays.com') }}
This is an automated transactional notification regarding your verified booking or account activity on MalonStays.

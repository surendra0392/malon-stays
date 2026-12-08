{{ $subject }}
==============================================

{{ !empty($contentText) ? $contentText : strip_tags($contentHtml) }}

----------------------------------------------
You are receiving this email because you opted in to marketing updates from MalonStays.
@if (!empty($unsubscribeUrl))
To unsubscribe from marketing emails, visit:
{{ $unsubscribeUrl }}
@endif

MalonStays — Space for Every Story.
Hyderabad | Guntur | Vijayawada | Visakhapatnam

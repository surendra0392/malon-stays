@extends('emails.layouts.malon')

@section('content')
<div style="font-size: 15px; line-height: 1.6; color: #2E2A26;">
    {!! $contentHtml !!}
</div>

<div style="margin-top: 32px; padding-top: 20px; border-top: 1px solid #E6D8C9; font-size: 12px; color: #5C534A; text-align: center;">
    <p style="margin: 0 0 8px 0;">You are receiving this email because you opted in to marketing updates from MalonStays.</p>
    @if (!empty($unsubscribeUrl))
        <p style="margin: 0;">
            <a href="{{ $unsubscribeUrl }}" style="color: #2E2A26; text-decoration: underline;">Unsubscribe from marketing emails</a>
        </p>
    @endif
</div>
@endsection

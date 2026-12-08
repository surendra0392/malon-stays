@extends('emails.layouts.malon')

@section('content')
    @if (!empty($mascotUrl))
        <div style="margin: 0 0 16px 0; text-align: center;">
            <img
                src="{{ $mascotUrl }}"
                alt="{{ $mascotAlt ?? '' }}"
                width="96"
                height="64"
                style="display: inline-block; width: 96px; height: 64px; border: 0; outline: none; text-decoration: none;"
            >
        </div>
    @endif

    <h2 class="title">{{ $title }}</h2>

    <div class="content">
        {!! nl2br(e($body)) !!}
    </div>

    @if (!empty($details))
        <div class="details-box">
            <table>
                @foreach ($details as $label => $val)
                    <tr>
                        <td class="details-label">{{ $label }}</td>
                        <td class="details-value">{{ $val }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if (!empty($actionUrl) && !empty($actionText))
        <div class="btn-wrapper">
            <a href="{{ $actionUrl }}" class="btn">{{ $actionText }}</a>
        </div>
    @endif
@endsection

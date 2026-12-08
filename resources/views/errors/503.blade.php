@extends('errors.layout')

@section('code', '503')
@section('illustration')
    <img src="/brand/malon/mascot/error-server.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Scheduled Maintenance')
@section('message')
    {{ filled($exception?->getMessage()) ? $exception->getMessage() : 'MalonStays is currently undergoing scheduled maintenance to serve you better. Please check back shortly.' }}
@endsection
@section('secondary_action')
    <button type="button" onclick="window.location.reload()" class="btn btn-secondary">Check Again</button>
@endsection

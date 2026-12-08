@extends('errors.layout')

@section('code', '429')
@section('illustration')
    <img src="/brand/malon/mascot/error-server.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Too Many Requests')
@section('message', 'We received too many requests from your connection in a short window. Please pause briefly and try again.')
@section('secondary_action')
    <button type="button" onclick="window.location.reload()" class="btn btn-secondary">Try Again</button>
@endsection

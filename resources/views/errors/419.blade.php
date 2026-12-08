@extends('errors.layout')

@section('code', '419')
@section('illustration')
    <img src="/brand/malon/mascot/error-server.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Session Expired')
@section('message', 'For your security, your page session timed out. Please refresh and submit your request again.')
@section('secondary_action')
    <button type="button" onclick="window.location.reload()" class="btn btn-secondary">Refresh Page</button>
@endsection

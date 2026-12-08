@extends('errors.layout')

@section('code', '403')
@section('illustration')
    <img src="/brand/malon/mascot/error-server.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Access Restricted')
@section('message', 'You do not have permission to view this page or perform this action. If you switched accounts recently, please sign in with the authorized portal account.')
@section('secondary_action')
    <a href="/search" class="btn btn-secondary">Browse Verified Stays</a>
@endsection

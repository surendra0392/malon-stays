@extends('errors.layout')

@section('code', '404')
@section('illustration')
    <img src="/brand/malon/mascot/error-not-found.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Page Not Found')
@section('message', 'The stay, link, or page you are looking for may have moved or is no longer available on MalonStays.')
@section('secondary_action')
    <a href="/search" class="btn btn-secondary">Browse Verified Stays</a>
@endsection

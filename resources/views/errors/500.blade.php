@extends('errors.layout')

@section('code', '500')
@section('illustration')
    <img src="/brand/malon/mascot/error-server.webp" width="438" height="400" alt="" aria-hidden="true" class="mascot-visual">
@endsection
@section('title', 'Something Went Wrong')
@section('message', 'We hit an unexpected issue while completing your request. Our engineering team has been notified and your data remains safe.')
@section('secondary_action')
    <a href="/contact" class="btn btn-secondary">Contact Support</a>
@endsection

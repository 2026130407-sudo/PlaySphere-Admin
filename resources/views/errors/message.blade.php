@extends('layouts.base')
@section('title', $heading)

@section('page')
<main class="min-vh-100 d-flex flex-column align-items-center justify-content-center text-center p-3">
    <p class="display-4 fw-bold mb-0">{{ $code }}</p>
    <h1 class="h4">{{ $heading }}</h1>
    <p class="text-secondary">{{ $text }}</p>
    <a class="btn btn-primary" href="{{ url('/') }}">Back to the dashboard</a>
</main>
@endsection

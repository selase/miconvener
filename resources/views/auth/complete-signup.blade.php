@extends('layouts.auth')
@section('page-title', 'Complete signup')
@section('content')
<h1 class="text-2xl font-bold text-slate-900">Create your organisation</h1>
<p class="mt-3 text-sm text-slate-600">Your email is verified. Continue to create {{ auth()->user()->pending_signup['organization_name'] }} and finish setup.</p>
@if ($errors->any())
<div role="alert" class="mt-4 text-sm text-red-700">{{ $errors->first() }} Please contact support if your chosen organisation address is no longer available.</div>
@endif
<form method="POST" action="{{ route('register.complete') }}" class="mt-6">
@csrf
<button type="submit" class="w-full rounded-xl bg-blue-600 px-4 py-3 text-sm font-semibold text-white">Create your organisation</button>
</form>
@endsection

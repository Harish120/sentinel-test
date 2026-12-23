@extends('layouts.app')

@section('title', 'Confirm password')

@section('content')
    <div class="card p-4 mx-auto" style="max-width: 420px;">
        <h2 class="text-center mb-2">Confirm your password</h2>
        <p class="text-muted text-center" style="font-size:.9rem;">
            Signing out your other devices is a sensitive action. Type your password to continue.
            You won't be asked again for {{ intdiv(config('auth.password_timeout', 10800), 3600) }} hours.
        </p>

        <form method="POST" action="{{ route('password.confirm.store') }}">
            @csrf
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <input type="password" id="password" name="password" class="form-control @error('password') is-invalid @enderror"
                       required autofocus autocomplete="current-password">
                @error('password')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
            <button class="btn btn-primary w-100">Confirm</button>
        </form>

        <div class="text-center mt-3">
            <a href="{{ route('sessions.index') }}" class="text-muted" style="font-size:.9rem;">Cancel</a>
        </div>
    </div>
@endsection

@extends('layouts.app')

@section('title', '2FA Verification')

@section('content')
    <div class="card p-4 mb-3">
        <h2 class="text-center mb-4">Two-Factor Authentication</h2>
        <p class="text-center">Enter the code from your authenticator app.</p>
        <form method="POST" action="{{ route('two-factor.verify.code') }}">
            @csrf
            <div class="mb-3">
                <label for="code" class="form-label">2FA Code</label>
                <input type="text" name="code" id="code" class="form-control" placeholder="Enter 6-digit code"
                       inputmode="numeric" autocomplete="one-time-code" required autofocus>
                @error('code')
                <div class="text-danger mt-1">{{ $message }}</div>
                @enderror
            </div>
            <div class="d-grid">
                <button type="submit" class="btn btn-primary">Verify</button>
            </div>
        </form>
    </div>

    <div class="card p-4">
        <h5 class="mb-2">Lost your phone?</h5>
        <p class="text-muted" style="font-size:.9rem;">Use one of the recovery codes you saved when you turned on 2FA. Each code works once.</p>
        <form method="POST" action="{{ route('two-factor.verify.recovery') }}">
            @csrf
            <div class="mb-3">
                <label for="recovery_code" class="form-label">Recovery code</label>
                <input type="text" name="recovery_code" id="recovery_code" class="form-control"
                       placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" required>
                @error('recovery_code')
                <div class="text-danger mt-1">{{ $message }}</div>
                @enderror
            </div>
            <div class="d-grid">
                <button type="submit" class="btn btn-outline-secondary">Use recovery code</button>
            </div>
        </form>
    </div>
@endsection

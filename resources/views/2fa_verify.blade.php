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
            @if(config('sentinel-log.two_factor.trusted_devices.enabled'))
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="remember_device" value="1" id="remember_device">
                    <label class="form-check-label" for="remember_device">
                        Remember this device for {{ config('sentinel-log.two_factor.trusted_devices.days') }} days
                    </label>
                    <div class="text-muted" style="font-size:.8rem;">Only tick this on your own device. You can remove it later under Active sessions.</div>
                </div>
            @endif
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

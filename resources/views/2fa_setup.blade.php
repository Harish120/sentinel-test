@extends('layouts.app')

@section('title', 'Setup 2FA')

@section('content')
    @if(session('success'))
        <div class="alert alert-success text-center mb-4">{{ session('success') }}</div>
    @endif

    @if(session('recovery_codes'))
        <div class="card p-4 mb-4 border-warning">
            <h5 class="mb-2">Your recovery codes</h5>
            <p class="text-muted" style="font-size:.9rem;">
                Save these somewhere safe. Each one lets you sign in once if you lose your phone.
                <strong>They won't be shown again.</strong>
            </p>
            <div class="row g-2 mb-0">
                @foreach(session('recovery_codes') as $code)
                    <div class="col-6"><code class="fs-6">{{ $code }}</code></div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="card p-4">
        <h2 class="text-center mb-4">Two-Factor Authentication</h2>

        @if(auth()->user()->two_factor_enabled_at)
            @php($remaining = app(\Harryes\SentinelLog\Services\TwoFactorAuthenticationService::class)->remainingRecoveryCodes(auth()->user()))
            <div class="alert alert-success text-center">
                <strong>2FA is enabled</strong><br>
                Enabled on: {{ auth()->user()->two_factor_enabled_at->format('Y-m-d H:i:s') }}<br>
                Recovery codes left: {{ $remaining }}
            </div>
            @if($remaining < 3)
                <div class="alert alert-warning text-center">You're running low on recovery codes. Create new ones below.</div>
            @endif
            <div class="d-flex justify-content-center gap-2">
                <form method="POST" action="{{ route('two-factor.recovery-codes') }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-primary">New recovery codes</button>
                </form>
                <form method="POST" action="{{ route('2fa.disable') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger">Disable 2FA</button>
                </form>
            </div>

        @elseif($qrCodeUrl ?? false)
            <div class="alert alert-info text-center">
                <p>Scan this QR code with your authenticator app (e.g., Google Authenticator):</p>
                <img src="https://api.qrserver.com/v1/create-qr-code/?data={{ urlencode($qrCodeUrl) }}&size=200x200"
                     alt="2FA QR Code" class="mx-auto d-block mb-3">
                <p>Or enter this secret manually: <code>{{ $secret }}</code></p>
                <p class="mb-0" style="font-size:.8rem;">This demo draws the QR code with a public web service. A real app should draw it on its own server, because the code contains the secret.</p>
            </div>
            <form method="POST" action="{{ route('two-factor.setup') }}" class="text-center">
                @csrf
                <div class="mb-3">
                    <label for="code" class="form-label">Verify Code</label>
                    <input type="text" name="code" id="code" class="form-control"
                           placeholder="Enter 6-digit code" inputmode="numeric" autocomplete="one-time-code" required>
                    @error('code')
                        <div class="text-danger mt-1">{{ $message }}</div>
                    @enderror
                </div>
                <button type="submit" class="btn btn-primary">Enable 2FA</button>
            </form>

        @else
            <div class="alert alert-warning text-center">
                <strong>2FA is not enabled</strong><br>
                Set up 2FA to add an extra layer of security.
            </div>
            <form method="POST" action="{{ route('two-factor.setup') }}" class="text-center">
                @csrf
                <button type="submit" class="btn btn-primary">Generate 2FA QR Code</button>
            </form>
        @endif
    </div>
@endsection

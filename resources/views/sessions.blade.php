@extends('layouts.app')

@section('title', 'Active sessions')

@section('content')
    @if(session('success'))
        <div class="alert alert-success text-center mb-4">{{ session('success') }}</div>
    @endif

    <div class="card p-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="mb-0">Active sessions</h2>
            <a href="{{ route('dashboard') }}" class="btn btn-sm btn-outline-secondary">Back to dashboard</a>
        </div>
        <p class="text-muted" style="font-size:.9rem;">
            Devices signed in to your account. Signing out a device logs it out on its next request.
            This demo allows {{ config('sentinel-log.sessions.max_active') }} sessions at once.
            When all are in use, a new sign-in is refused until you sign out a device here
            or one has been idle for {{ config('session.lifetime') }} minutes.
        </p>

        <div class="table-responsive">
            <table class="table table-sm align-middle mb-3" style="font-size:.88rem;">
                <thead class="table-light">
                    <tr>
                        <th>Device</th>
                        <th>IP</th>
                        <th>Location</th>
                        <th>Last active</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($sessions as $session)
                        @php($loc = $session->location ?? [])
                        <tr>
                            <td>
                                {{ $session->device }}
                                @if($session->is_current)
                                    <span class="badge bg-success ms-1">This device</span>
                                @endif
                            </td>
                            <td>{{ $session->ip_address }}</td>
                            <td>{{ collect([$loc['city'] ?? null, $loc['country'] ?? null])->filter()->implode(', ') ?: '—' }}</td>
                            <td>{{ $session->last_activity?->diffForHumans() ?? '—' }}</td>
                            <td class="text-end">
                                @unless($session->is_current)
                                    <form method="POST" action="{{ route('sessions.destroy', $session->reference) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger">Sign out</button>
                                    </form>
                                @endunless
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted">No tracked sessions.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($sessions->where('is_current', false)->isNotEmpty())
            <form method="POST" action="{{ route('sessions.destroy-others') }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-danger">Sign out all other devices</button>
            </form>
        @endif
    </div>

    <div class="card p-4 mt-4">
        <h2 class="mb-2">Trusted devices</h2>
        <p class="text-muted" style="font-size:.9rem;">
            Browsers where you ticked "Remember this device" skip the 2FA code for
            {{ config('sentinel-log.two_factor.trusted_devices.days') }} days. Changing your password ends
            the trust everywhere. Remove a device you no longer use, or one you don't recognise.
        </p>

        <div class="table-responsive">
            <table class="table table-sm align-middle mb-3" style="font-size:.88rem;">
                <thead class="table-light">
                    <tr>
                        <th>Device</th>
                        <th>IP</th>
                        <th>Last used</th>
                        <th>Trusted until</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($trustedDevices as $device)
                        <tr>
                            <td>
                                {{ $device->name ?: 'Unknown device' }}
                                @if($device->is_current)
                                    <span class="badge bg-success ms-1">This browser</span>
                                @endif
                            </td>
                            <td>{{ $device->ip_address ?? '—' }}</td>
                            <td>{{ $device->last_used_at?->diffForHumans() ?? 'Not yet' }}</td>
                            <td>{{ $device->expires_at->toFormattedDateString() }}</td>
                            <td class="text-end">
                                <form method="POST" action="{{ route('trusted-devices.destroy', $device->id) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger">Stop trusting</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-muted">No trusted devices.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($trustedDevices->count() > 1)
            <form method="POST" action="{{ route('trusted-devices.destroy-all') }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-danger">Stop trusting all devices</button>
            </form>
        @endif
    </div>

    <div class="card p-4 mt-4" id="change-password">
        <h2 class="mb-2">Change password <span class="badge bg-success" style="font-size:.6rem;vertical-align:middle;">new in v1.6</span></h2>
        <p class="text-muted" style="font-size:.9rem;">
            This browser stays signed in. Every other session above, and any "remember me" login,
            is signed out on its next request, and you get a "Your password was changed" email.
        </p>

        @if($errors->hasAny(['current_password', 'password']))
            <div class="alert alert-danger" style="font-size:.9rem;">
                {{ $errors->first('current_password') ?: $errors->first('password') }}
            </div>
        @endif

        <form method="POST" action="{{ route('password.update') }}" style="max-width:420px;">
            @csrf
            @method('PUT')
            <div class="mb-2">
                <label class="form-label" for="current_password">Current password</label>
                <input class="form-control" type="password" id="current_password" name="current_password" autocomplete="current-password" required>
            </div>
            <div class="mb-2">
                <label class="form-label" for="password">New password</label>
                <input class="form-control" type="password" id="password" name="password" autocomplete="new-password" minlength="8" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password_confirmation">Repeat new password</label>
                <input class="form-control" type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" minlength="8" required>
            </div>
            <button class="btn btn-primary">Change password</button>
        </form>
    </div>
@endsection

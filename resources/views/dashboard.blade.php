@extends('layouts.app')

@section('title', 'Dashboard')

@section('content')

    {{-- Flash messages --}}
    @if(session('success'))
        <div class="alert alert-success text-center mb-4">{{ session('success') }}</div>
    @endif

    {{-- Welcome card --}}
    <div class="card p-4 mb-4">
        <h2 class="mb-1">Welcome, {{ auth()->user()->name }}!</h2>
        <p class="text-muted mb-0">{{ auth()->user()->email }}</p>
    </div>

    {{-- Action buttons --}}
    <div class="card p-4 mb-4">
        <h5 class="mb-3">Actions</h5>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('sso.generate') }}" class="btn btn-secondary">Generate SSO Token</a>
            <a href="{{ route('sso.login') }}" class="btn btn-info text-white">SSO Login</a>
            <a href="{{ route('two-factor.setup') }}" class="btn btn-warning">
                {{ auth()->user()->two_factor_enabled_at ? 'Manage 2FA' : 'Setup 2FA' }}
            </a>
            <a href="{{ route('sessions.index') }}" class="btn btn-primary">Active Sessions</a>
            <a href="{{ route('changelog') }}" class="btn btn-outline-primary">Changelog</a>
        </div>
    </div>

    {{-- Security events, recorded by App\Support\SecurityEventLog --}}
    @php
        $securityEvents = app(\App\Support\SecurityEventLog::class)->recent(auth()->user());
    @endphp
    <div class="card p-4 mb-4">
        <h5 class="mb-1">Recent Security Events</h5>
        <p class="text-muted" style="font-size:.85rem;">
            SentinelLog dispatches a Laravel event when something needs attention.
            This demo listens for all of them and lists the ones about your account here.
        </p>
        @if(empty($securityEvents))
            <p class="text-muted mb-0">None yet. Try six wrong 2FA codes in a row, or sign in with a recovery code.</p>
        @else
            <ul class="list-group list-group-flush" style="font-size:.88rem;">
                @foreach($securityEvents as $event)
                    <li class="list-group-item px-0">
                        <span class="badge bg-danger me-1">{{ $event['name'] }}</span>
                        {{ $event['details'] }}
                        <span class="text-muted">· {{ \Illuminate\Support\Carbon::parse($event['at'])->diffForHumans() }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    {{-- Device Recognition --}}
    <div class="card p-4 mb-4">
        <h5 class="mb-3">Current Device</h5>
        @php
            $logs = \Harryes\SentinelLog\Models\AuthenticationLog::where('authenticatable_id', auth()->id())
                ->where('authenticatable_type', \App\Models\User::class)
                ->latest('event_at')
                ->take(5)
                ->get();
            $info = optional($logs->firstWhere('device_info', '!=', null))->device_info ?? [];
            $device = \Harryes\SentinelLog\Support\NotificationFormatter::device($info ?: ['browser' => request()->userAgent()]);
        @endphp
        <p class="mb-1"><strong>Device:</strong> {{ $device }}</p>
        <p class="text-muted mb-0" style="font-size:.85rem;">
            The package recognises this browser by an HttpOnly <code>sentinel_device_token</code> cookie.
            Its value is a secret, so it isn't shown here, and the database stores only a hash of it.
        </p>
    </div>

    {{-- Recent Authentication Logs --}}
    <div class="card p-4 mb-4">
        <h5 class="mb-3">Recent Authentication Logs</h5>

        @if($logs->isEmpty())
            <p class="text-muted mb-0">No logs recorded yet.</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0" style="font-size:.83rem;">
                    <thead class="table-light">
                        <tr>
                            <th>Event</th>
                            <th>IP</th>
                            <th>Location</th>
                            <th>When</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($logs as $log)
                            @php
                                $loc  = $log->location  ?? [];
                            @endphp
                            <tr>
                                <td>
                                    <span class="badge {{ $log->is_successful ? 'bg-success' : 'bg-danger' }}">
                                        {{ $log->event_name }}
                                    </span>
                                </td>
                                <td>{{ $log->ip_address ?? '—' }}</td>
                                <td>
                                    {{ $loc['city'] ?? '' }}
                                    @if(!empty($loc['country'])), {{ $loc['country'] }}@endif
                                </td>
                                <td>{{ $log->event_at?->diffForHumans() ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

@endsection

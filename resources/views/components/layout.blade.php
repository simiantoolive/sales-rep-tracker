<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Sales Rep Tracker' }}</title>
    <style>
        :root { --ink: #1f2933; --muted: #6b7785; --line: #e3e8ee; --accent: #2563eb; --stop: #dc2626; --bg: #f6f8fa; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--bg); }
        header { background: #fff; border-bottom: 1px solid var(--line); padding: 14px 24px; display: flex; align-items: center; gap: 16px; }
        header a.brand { font-weight: 700; color: var(--ink); text-decoration: none; }
        main { padding: 24px; max-width: 1400px; margin: 0 auto; }
        a { color: var(--accent); }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: 12px 16px; border-bottom: 1px solid var(--line); }
        th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); }
        .muted { color: var(--muted); }
        .pill { display: inline-block; font-size: 12px; padding: 2px 8px; border-radius: 999px; background: #eef2ff; color: #3730a3; }
    </style>
    @stack('head')
</head>
<body>
    <header>
        <a class="brand" href="{{ route('sales-reps.index') }}">Sales Rep Tracker</a>
        <span class="muted">Times shown in {{ config('tracking.timezone') }} · Shift {{ \App\Support\TrackingDay::shiftLabel() }}</span>
        @auth
            <form method="POST" action="{{ route('logout') }}" style="margin-left:auto">
                @csrf
                <span class="muted">{{ auth()->user()->name }}</span>
                <button type="submit" style="font:inherit;margin-left:8px;padding:4px 10px;border:1px solid var(--line);border-radius:6px;background:#fff;cursor:pointer">Sign out</button>
            </form>
        @endauth
    </header>
    <main>
        {{ $slot }}
    </main>
    @stack('scripts')
</body>
</html>

@props(['title' => 'Sales Rep Tracker', 'leaflet' => false])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} — {{ config('app.name') }}</title>
    @if ($leaflet)
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    @endif
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f5f7fa;
            color: #1f2937;
            line-height: 1.5;
        }
        a { color: #2563eb; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .topbar {
            background: #111827;
            color: #f9fafb;
            padding: 0.75rem 1.25rem;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }
        .topbar-brand { font-weight: 700; font-size: 1rem; color: #fff; }
        .topbar-nav { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
        .nav-link {
            color: #d1d5db;
            padding: 0.4rem 0.75rem;
            border-radius: 6px;
            font-size: 0.9rem;
            font-weight: 500;
        }
        .nav-link:hover { background: #1f2937; color: #fff; text-decoration: none; }
        .nav-link.active { background: #2563eb; color: #fff; }
        .topbar-user { display: flex; align-items: center; gap: 0.75rem; font-size: 0.85rem; color: #d1d5db; }
        .container { max-width: 1160px; margin: 1.25rem auto; padding: 0 1rem; }
        .card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            padding: 1.25rem;
            margin-bottom: 1.25rem;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
        }
        .page-header {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            margin-bottom: 1rem;
        }
        .page-header h1 { margin: 0; font-size: 1.35rem; }
        .badge {
            display: inline-block;
            padding: 0.2rem 0.55rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        .badge-demo { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; }
        .badge-info { background: #dbeafe; color: #1e40af; }
        .form-row { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: flex-end; }
        .field { display: flex; flex-direction: column; gap: 0.3rem; min-width: 180px; }
        .field label { font-size: 0.85rem; font-weight: 600; color: #374151; }
        input[type="text"], input[type="email"], input[type="password"], input[type="date"], select {
            padding: 0.5rem 0.65rem;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 0.9rem;
            background: #fff;
            color: #111827;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0.52rem 0.95rem;
            border-radius: 6px;
            font-size: 0.9rem;
            font-weight: 600;
            border: 1px solid transparent;
            cursor: pointer;
        }
        .btn-primary { background: #2563eb; color: #fff; }
        .btn-primary:hover { background: #1d4ed8; }
        .btn-secondary { background: #fff; color: #374151; border-color: #d1d5db; }
        .btn-secondary:hover { background: #f3f4f6; }
        .btn-danger { background: #dc2626; color: #fff; }
        .btn-danger:hover { background: #b91c1c; }
        .btn-sm { padding: 0.35rem 0.7rem; font-size: 0.82rem; }
        .alert {
            padding: 0.75rem 1rem;
            border-radius: 6px;
            margin-bottom: 1rem;
            font-size: 0.9rem;
        }
        .alert-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .alert-empty { background: #f9fafb; color: #4b5563; border: 1px solid #e5e7eb; }
        .grid-2 { display: grid; grid-template-columns: 1fr 1.25fr; gap: 1.25rem; align-items: start; }
        @media (max-width: 860px) { .grid-2 { grid-template-columns: 1fr; } }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 0.88rem; }
        th, td { text-align: left; padding: 0.6rem 0.65rem; border-bottom: 1px solid #e5e7eb; }
        th { background: #f9fafb; font-weight: 600; color: #374151; }
        tr.clickable { cursor: pointer; }
        tr.clickable:hover { background: #eff6ff; }
        tr.selected { background: #dbeafe !important; }
        .map-box { height: 460px; width: 100%; border-radius: 6px; border: 1px solid #d1d5db; }
        .muted { color: #6b7280; font-size: 0.84rem; }
        .stop-marker-icon {
            background: #2563eb;
            color: #fff;
            border: 2px solid #fff;
            border-radius: 50%;
            width: 26px;
            height: 26px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 12px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.3);
        }
        .stop-marker-icon.highlighted {
            background: #dc2626;
            transform: scale(1.25);
        }
    </style>
</head>
<body>
@auth
    <header class="topbar">
        <div class="topbar-brand">{{ config('app.name') }}</div>
        <nav class="topbar-nav" aria-label="Report navigation">
            <a href="{{ route('reports.stops') }}" class="nav-link {{ request()->routeIs('reports.stops') ? 'active' : '' }}">Stop Report</a>
            <a href="{{ route('reports.zones') }}" class="nav-link {{ request()->routeIs('reports.zones') ? 'active' : '' }}">Zone Report</a>
        </nav>
        <div class="topbar-user">
            <span>{{ auth()->user()->name }} (Admin)</span>
            <form method="POST" action="{{ route('logout') }}" style="margin:0;">
                @csrf
                <button type="submit" class="btn btn-secondary btn-sm">Log out</button>
            </form>
        </div>
    </header>
@endauth

<main class="container">
    {{ $slot }}
</main>
</body>
</html>

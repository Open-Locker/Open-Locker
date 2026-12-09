<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Privacy policy') }} - {{ config('app.name', 'Open Locker') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('storage/assets/logo.svg') }}">
    <link rel="apple-touch-icon" href="{{ asset('storage/assets/logo.svg') }}">

    <style>
        :root {
            color-scheme: light;
            --page-bg: #f5f7fb;
            --surface: #ffffff;
            --text: #111827;
            --text-muted: #6b7280;
            --primary: #5b50d6;
            --shadow: 0 24px 48px rgba(15, 23, 42, 0.12);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            background:
                radial-gradient(circle at top, rgba(91, 80, 214, 0.12), transparent 30%),
                linear-gradient(180deg, #f8f9ff 0%, var(--page-bg) 100%);
            color: var(--text);
        }

        main {
            min-height: 100vh;
            display: flex;
            justify-content: center;
            padding: 24px 16px;
        }

        .panel {
            width: min(100%, 760px);
            align-self: flex-start;
            background: var(--surface);
            border: 1px solid rgba(91, 80, 214, 0.12);
            border-radius: 24px;
            box-shadow: var(--shadow);
            padding: 28px;
        }

        .brand {
            margin-bottom: 24px;
        }

        .meta {
            margin: 0 0 24px;
            color: var(--text-muted);
            font-size: 0.9rem;
        }

        .content {
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        .content > :first-child {
            margin-top: 0;
        }

        .content h1,
        .content h2,
        .content h3 {
            line-height: 1.25;
            letter-spacing: -0.01em;
        }

        .content a {
            color: var(--primary);
        }

        .content table {
            width: 100%;
            border-collapse: collapse;
        }

        .content th,
        .content td {
            border: 1px solid #e5e7eb;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
        }

        .empty {
            margin: 0;
            color: var(--text-muted);
            line-height: 1.6;
        }
    </style>
</head>
<body>
<main>
    <article class="panel" aria-label="{{ __('Privacy policy') }}">
        <div class="brand">
            @include('filament.brand')
        </div>

        @if ($version)
            <p class="meta">
                {{ __('Version :version, published :date', [
                    'version' => $version->version,
                    'date' => $version->published_at->locale(app()->getLocale())->isoFormat('LL'),
                ]) }}
            </p>

            <div class="content">
                {!! $content !!}
            </div>
        @else
            <h1>{{ __('Privacy policy') }}</h1>
            <p class="empty">{{ __('This server has not published a privacy policy yet.') }}</p>
        @endif
    </article>
</main>
</body>
</html>

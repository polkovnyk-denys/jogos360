<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Jogos')</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f2f6f4;
            --surface: #ffffff;
            --border: #c5d4ce;
            --text: #17272a;
            --muted: #45625d;
            --brand: #14584f;
            --brand-hover: #0e463e;
            --focus: #aa5b21;
            --error: #b42318;
            --error-bg: #fef3f2;
            --valid: #188038;
            font: 100%/1.55 system-ui, -apple-system, sans-serif;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100dvh;
            display: grid;
            place-items: center;
            padding: clamp(1rem, 5vw, 3rem) 1rem;
            background: var(--bg);
            color: var(--text);
        }
        main {
            width: 100%;
            max-width: 30rem;
            padding: clamp(1.5rem, 5vw, 2.75rem);
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 1.25rem;
            box-shadow: 0 12px 32px rgb(23 39 42 / 6%);
        }
        .brand {
            display: inline-block;
            margin-block-end: .75rem;
            padding: .2rem .65rem;
            border-radius: 999px;
            background: #e6f0ed;
            color: var(--brand);
            font-size: .85rem;
            font-weight: 700;
            letter-spacing: .02em;
        }
        h1 {
            margin: 0 0 .65rem;
            font-size: clamp(1.65rem, 5vw, 2.2rem);
            line-height: 1.15;
            overflow-wrap: anywhere;
        }
        .lead {
            margin: 0 0 1.5rem;
            color: var(--muted);
            overflow-wrap: anywhere;
        }
        .field {
            display: flex;
            flex-direction: column;
            align-items: stretch;
            gap: .25rem;
            margin-block-end: 1.25rem;
        }
        label {
            font-weight: 600;
            cursor: pointer;
        }
        .hint {
            display: block;
            color: var(--muted);
            font-size: .875rem;
        }
        input[type="email"],
        input[type="password"],
        input[type="text"] {
            width: 100%;
            min-height: 48px;
            padding: .65rem .85rem;
            font: inherit;
            font-size: max(1rem, 1em);
            color: var(--text);
            background: var(--surface);
            border: 1px solid #6b7f7b;
            border-radius: .65rem;
        }
        .password-wrap {
            display: flex;
            gap: .5rem;
            align-items: stretch;
        }
        .password-wrap input {
            flex: 1 1 auto;
            min-width: 0;
        }
        .toggle-btn {
            min-height: 48px;
            padding: 0 .9rem;
            font: inherit;
            font-size: .92rem;
            font-weight: 600;
            color: var(--brand);
            background: #eef4f2;
            border: 1px solid var(--border);
            border-radius: .65rem;
            cursor: pointer;
            white-space: nowrap;
        }
        .toggle-btn:hover { background: #e1ece8; }
        .check-row {
            display: flex;
            align-items: center;
            gap: .6rem;
            min-height: 48px;
            margin-block-end: 1.25rem;
        }
        .check-row input[type="checkbox"] {
            width: 1.2rem;
            height: 1.2rem;
            margin: 0;
            accent-color: var(--brand);
            cursor: pointer;
        }
        .check-row label {
            font-weight: 500;
            padding: 10px 0;
        }
        .primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            min-height: 48px;
            padding: .75rem 1.25rem;
            font: inherit;
            font-weight: 650;
            color: #fff;
            background: var(--brand);
            border: 0;
            border-radius: .65rem;
            text-decoration: none;
            cursor: pointer;
        }
        .primary:hover { background: var(--brand-hover); }
        .primary:disabled { opacity: .65; cursor: progress; }
        .alert-error {
            margin-block-end: 1.25rem;
            padding: .75rem .95rem;
            border-radius: .65rem;
            border: 1px solid #f5c2c0;
            background: var(--error-bg);
            color: var(--error);
            font-weight: 500;
        }
        .error-msg {
            display: none;
            color: var(--error);
            font-size: .875rem;
            margin-block-start: .2rem;
        }
        :is(input:user-invalid, input.user-invalid-fallback) {
            border-color: var(--error);
            background-color: var(--error-bg);
        }
        :is(input:user-invalid, input.user-invalid-fallback) + .error-msg,
        .field:has(:is(input:user-invalid, input.user-invalid-fallback)) .error-msg {
            display: block;
        }
        :is(input:user-valid, input.user-valid-fallback) {
            border-color: var(--valid);
        }
        .meta {
            margin: 1.25rem 0;
            display: grid;
            grid-template-columns: auto 1fr;
            gap: .5rem 1rem;
        }
        .meta dt { color: var(--muted); }
        .meta dd { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
        .note {
            margin: 1rem 0 0;
            color: var(--muted);
            font-size: .9rem;
            text-align: center;
        }
        .links {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem 1.25rem;
            margin-block-start: 1.25rem;
        }
        .links a {
            color: var(--brand);
            font-weight: 600;
        }
        :focus-visible {
            outline: 3px solid var(--focus);
            outline-offset: 2px;
        }
        .visually-hidden:where(:not(:focus-within, :active)) {
            position: absolute !important;
            clip-path: inset(50%) !important;
            overflow: hidden !important;
            width: 1px !important;
            height: 1px !important;
            margin: -1px !important;
            padding: 0 !important;
            border: 0 !important;
            white-space: nowrap !important;
        }
        @media (pointer: coarse) {
            input[type="email"],
            input[type="password"],
            input[type="text"],
            .toggle-btn,
            .primary { min-height: 52px; }
        }
    </style>
</head>
<body>
    <main>
        @yield('content')
    </main>
    @stack('scripts')
</body>
</html>

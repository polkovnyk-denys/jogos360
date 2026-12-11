<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Jogos')</title>
    <style>
        :root {
            color-scheme: light;
            --bg: #f2f6f4;
            --surface: #ffffff;
            --surface-alt: #f7faf9;
            --border: #c5d4ce;
            --text: #17272a;
            --muted: #45625d;
            --brand: #14584f;
            --brand-hover: #0e463e;
            --focus: #aa5b21;
            --error: #b42318;
            --error-bg: #fef3f2;
            --valid: #188038;
            --valid-bg: #ecfdf3;
            --warn: #9a3412;
            --warn-bg: #fff7ed;
            --warn-border: #fdba74;
            --info: #1d4ed8;
            --info-bg: #eff6ff;
            font: 100%/1.55 system-ui, -apple-system, sans-serif;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-block-size: 100dvb;
            display: grid;
            place-items: center;
            padding: clamp(1rem, 4vw, 2.5rem) 1rem;
            background: var(--bg);
            color: var(--text);
        }
        main {
            inline-size: 100%;
            max-inline-size: 30rem;
            padding: clamp(1.25rem, 4vw, 2.25rem);
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 1.25rem;
            box-shadow: 0 12px 32px rgb(23 39 42 / 6%);
        }
        main.wide {
            max-inline-size: 74rem;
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
        .dash-header {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: safe center;
            gap: 1rem 1.5rem;
            padding-block-end: 1.25rem;
            border-block-end: 1px solid var(--border);
            margin-block-end: 1.5rem;
        }
        .dash-nav ul {
            display: flex;
            flex-wrap: wrap;
            align-items: safe center;
            gap: .65rem .85rem;
            list-style: none;
            margin: 0;
            padding: 0;
        }
        .btn-secondary,
        .btn-outline {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .4rem;
            min-block-size: 44px;
            padding: .55rem 1rem;
            font: inherit;
            font-weight: 600;
            border-radius: .65rem;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-secondary {
            color: #fff;
            background: var(--brand);
            border: 0;
        }
        .btn-secondary:hover { background: var(--brand-hover); }
        .btn-outline {
            color: var(--brand);
            background: #eef4f2;
            border: 1px solid var(--border);
        }
        .btn-outline:hover { background: #e1ece8; }
        .section {
            margin-block-start: 1.75rem;
        }
        .section-head {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: safe center;
            gap: .75rem 1rem;
            margin-block-end: 1rem;
        }
        h2 {
            margin: 0;
            font-size: clamp(1.2rem, 2.5vw, 1.45rem);
            line-height: 1.25;
        }
        .subtext {
            margin: .25rem 0 0;
            color: var(--muted);
            font-size: .92rem;
        }
        .status-banner {
            margin-block-end: 1.25rem;
            padding: .95rem 1.1rem;
            border-radius: .85rem;
            border: 1px solid var(--border);
            background: var(--surface-alt);
        }
        .status-banner.is-ok {
            background: var(--valid-bg);
            border-color: #a6f4c5;
        }
        .status-banner.is-warn {
            background: var(--warn-bg);
            border-color: var(--warn-border);
            color: var(--warn);
        }
        .status-banner p { margin: .35rem 0 0; }
        .status-banner p:first-child { margin-block-start: 0; font-weight: 650; }
        .code-scroll {
            margin-block-start: .65rem;
            padding: .65rem .85rem;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: .55rem;
            overflow-x: auto;
            font-size: .85rem;
        }
        .stat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
            gap: .85rem;
            margin-block-end: 1.5rem;
        }
        .stat-card {
            padding: .9rem 1rem;
            border: 1px solid var(--border);
            border-radius: .85rem;
            background: var(--surface-alt);
        }
        .stat-label {
            display: block;
            color: var(--muted);
            font-size: .85rem;
            margin-block-end: .2rem;
        }
        .stat-value {
            font-size: 1.55rem;
            font-weight: 700;
            line-height: 1.15;
            font-variant-numeric: tabular-nums;
        }
        .filter-bar {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem 1rem;
            align-items: flex-end;
            margin-block-end: 1rem;
            padding: .85rem 1rem;
            border: 1px solid var(--border);
            border-radius: .85rem;
            background: var(--surface-alt);
        }
        .filter-group {
            display: flex;
            flex-direction: column;
            gap: .25rem;
            flex: 1 1 12rem;
            min-inline-size: 0;
        }
        select {
            min-block-size: 44px;
            padding: .5rem .75rem;
            font: inherit;
            color: var(--text);
            background: var(--surface);
            border: 1px solid #6b7f7b;
            border-radius: .6rem;
        }
        .table-wrapper {
            overflow: auto;
            max-inline-size: 100%;
            max-block-size: min(520px, 72dvb);
            border: 1px solid var(--border);
            border-radius: .85rem;
            scrollbar-gutter: stable;
            overscroll-behavior: contain;
            container-type: inline-size;
        }
        table {
            inline-size: 100%;
            border-collapse: separate;
            border-spacing: 0;
            text-align: start;
            font-size: .92rem;
        }
        caption {
            padding: .75rem 1rem;
            font-weight: 650;
            text-align: start;
            background: var(--surface-alt);
            border-block-end: 1px solid var(--border);
        }
        thead {
            position: sticky;
            inset-block-start: 0;
            z-index: 2;
        }
        th, td {
            padding: .7rem .85rem;
            border-block-end: 1px solid #e4ece9;
            vertical-align: top;
        }
        thead th {
            background: #eef4f2;
            font-weight: 700;
            white-space: nowrap;
            border-block-end: 1px solid var(--border);
        }
        tbody th {
            position: sticky;
            inset-inline-start: 0;
            z-index: 1;
            background: var(--surface);
            font-weight: 600;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        tbody tr:nth-child(even) td,
        tbody tr:nth-child(even) th {
            background: #fbfdfc;
        }
        tbody tr:last-child th,
        tbody tr:last-child td {
            border-block-end: 0;
        }
        .badge {
            display: inline-flex;
            align-items: center;
            gap: .3rem;
            padding: .15rem .55rem;
            border-radius: 999px;
            font-size: .82rem;
            font-weight: 650;
            white-space: nowrap;
        }
        .badge-ok { background: var(--valid-bg); color: var(--valid); }
        .badge-warn { background: var(--warn-bg); color: var(--warn); }
        .badge-error { background: var(--error-bg); color: var(--error); }
        .badge-muted { background: #eef4f2; color: var(--muted); }
        .badge-info { background: var(--info-bg); color: var(--info); }
        .ref-code {
            display: block;
            margin-block-start: .2rem;
            color: var(--muted);
            font-size: .8rem;
            overflow-wrap: anywhere;
        }
        .empty-state {
            padding: 1.5rem 1rem;
            border: 1px dashed var(--border);
            border-radius: .85rem;
            color: var(--muted);
            text-align: center;
        }
        @container (width < 680px) {
            table, thead, tbody, tr, th, td {
                display: block;
            }
            thead {
                display: none;
            }
            tbody tr {
                margin: .75rem;
                border: 1px solid var(--border);
                border-radius: .75rem;
                background: var(--surface);
            }
            tbody th {
                position: sticky;
                inset-block-start: 0;
                border-radius: .75rem .75rem 0 0;
                background: #eef4f2 !important;
                border-block-end: 1px solid var(--border);
            }
            td {
                display: flex;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: .25rem .75rem;
            }
            td::before {
                font-weight: 650;
                color: var(--muted);
            }
            .logs-table {
                --label-2: "Очередь";
                --label-3: "Статус";
                --label-4: "Проект";
                --label-5: "Получатель";
                --label-6: "Детали";
            }
            .pending-table {
                --label-2: "Событие / действие";
                --label-3: "Проект";
                --label-4: "Получатель";
                --label-5: "Состояние";
            }
            .logs-table td:nth-child(2)::before,
            .pending-table td:nth-child(2)::before { content: var(--label-2) ": "; }
            .logs-table td:nth-child(3)::before,
            .pending-table td:nth-child(3)::before { content: var(--label-3) ": "; }
            .logs-table td:nth-child(4)::before,
            .pending-table td:nth-child(4)::before { content: var(--label-4) ": "; }
            .logs-table td:nth-child(5)::before,
            .pending-table td:nth-child(5)::before { content: var(--label-5) ": "; }
            .logs-table td:nth-child(6)::before { content: var(--label-6) ": "; }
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
            select,
            .toggle-btn,
            .btn-secondary,
            .btn-outline,
            .primary { min-block-size: 52px; }
        }
    </style>
</head>
<body>
    <main class="@yield('main_class')">
        @yield('content')
    </main>
    @stack('scripts')
</body>
</html>

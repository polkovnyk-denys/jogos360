@extends('bot.layout')

@section('title', $user ? 'Кабинет · Jogos' : 'Вход · Jogos')
@section('main_class', $user ? 'wide' : '')

@section('content')
    @if ($user)
        <header class="dash-header">
            <div>
                <span class="brand">Jogos</span>
                <h1 id="account-heading">Вы вошли в систему</h1>
                <p class="subtext">{{ $user->name }} ({{ $user->email }}) · Авторизован</p>
            </div>
            <nav class="dash-nav" aria-label="Действия кабинета">
                <ul>
                    <li><a class="btn-outline" href="{{ route('queues.index') }}">Логи очередей</a></li>
                    <li><a class="btn-outline" href="#currency-rates-heading">Курсы валют</a></li>
                    <li><a class="btn-outline" href="{{ url('/up') }}">Статус сервера</a></li>
                    <li>
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button type="submit" class="btn-outline">Выйти</button>
                        </form>
                    </li>
                </ul>
            </nav>
        </header>

        @if (session('tick_status'))
            <div class="status-banner is-ok" role="status" aria-live="polite">
                <p><span aria-hidden="true">✅</span> {{ session('tick_status') }}</p>
            </div>
        @endif

        @if (session('currency_status'))
            <div class="status-banner is-ok" role="status" aria-live="polite">
                <p><span aria-hidden="true">✅</span> {{ session('currency_status') }}</p>
            </div>
        @endif

        @if (session('currency_error'))
            <div class="status-banner is-warn" role="alert">
                <p><span aria-hidden="true">⚠️</span> {{ session('currency_error') }}</p>
            </div>
        @endif

        <section class="section" aria-labelledby="queue-status-heading">
            <div class="section-head">
                <div>
                    <h2 id="queue-status-heading">Планировщик и очереди · последние {{ $monitor['windowMinutes'] }} минут</h2>
                    <p class="subtext">Окно наблюдения: {{ $monitor['sinceFormatted'] }} — {{ $monitor['nowFormatted'] }} ({{ $monitor['timezone'] }})</p>
                </div>
                <div class="dash-nav">
                    <ul>
                        <li>
                            <a class="btn-outline" href="{{ route('queues.index', array_filter(['queue' => $monitor['queueFilter'], 'status' => $monitor['statusFilter']])) }}">
                                <span aria-hidden="true">🔄</span> Обновить
                            </a>
                        </li>
                        <li>
                            <form method="POST" action="{{ route('queues.tick', array_filter(['queue' => $monitor['queueFilter'], 'status' => $monitor['statusFilter']])) }}">
                                @csrf
                                <button type="submit" class="btn-secondary">
                                    <span aria-hidden="true">▶️</span> Запустить bot:tick сейчас
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>

            @if ($monitor['lastTick'] && $monitor['lastTick']['recent'])
                <div class="status-banner {{ $monitor['lastTick']['status'] === 'tick_error' ? 'is-warn' : 'is-ok' }}">
                    <p>
                        @if ($monitor['lastTick']['status'] === 'tick_error')
                            <span aria-hidden="true">⚠️</span> Планировщик запускался, но зафиксированы ошибки
                        @else
                            <span aria-hidden="true">✅</span> Планировщик работает
                        @endif
                    </p>
                    <p>
                        Последний запуск <code>bot:tick</code>: <strong>{{ $monitor['lastTick']['formatted'] }}</strong>
                        ({{ $monitor['lastTick']['summary'] }}). Запусков за 10 мин: <strong>{{ $monitor['counts']['ticks'] }}</strong>.
                    </p>
                </div>
            @else
                <div class="status-banner is-warn" role="alert">
                    <p><span aria-hidden="true">⚠️</span> Планировщик <code>bot:tick</code> не запускался за последние {{ $monitor['windowMinutes'] }} минут</p>
                    <p>
                        @if ($monitor['lastTick'])
                            Последний известный запуск был: <strong>{{ $monitor['lastTick']['formatted'] }}</strong>.
                        @else
                            Зафиксированных запусков <code>bot:tick</code> в журнале ещё не было.
                        @endif
                        Проверьте cron на сервере (нужен CLI <code>php</code> ≥ 8.2, а не <code>lsphp</code>; запуск каждую минуту):
                    </p>
                    <pre class="code-scroll" role="region" aria-label="Команда cron для планировщика" tabindex="0"><code>{{ $monitor['cronCommand'] }}</code></pre>
                    <p class="subtext">
                        SAPI: <code>{{ $monitor['phpSapi'] }}</code> · <code>proc_open</code>: {{ $monitor['procOpenAvailable'] ? 'доступна' : 'отключена (используйте прямой вызов bot:tick)' }}.
                        Если <code>schedule:run</code> не подходит, можно вызывать напрямую: <code>{{ $monitor['directCronCommand'] }}</code>
                    </p>
                </div>
            @endif

            <div class="stat-grid" aria-label="Сводка за последние 10 минут">
                <div class="stat-card">
                    <span class="stat-label">Тиков за 10 мин</span>
                    <span class="stat-value">{{ $monitor['counts']['ticks'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Отправлено</span>
                    <span class="stat-value">{{ $monitor['counts']['sent'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Пропущено</span>
                    <span class="stat-value">{{ $monitor['counts']['skipped'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Повторы / ошибки</span>
                    <span class="stat-value">{{ $monitor['counts']['retry'] + $monitor['counts']['failed'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Ожидают в очереди</span>
                    <span class="stat-value">{{ $monitor['pending']['total'] }}</span>
                </div>
            </div>
        </section>

        <section class="section" aria-labelledby="queue-logs-heading">
            <div class="section-head">
                <h2 id="queue-logs-heading">Журнал отработки очередей за последние {{ $monitor['windowMinutes'] }} минут</h2>
            </div>

            <search>
                <form class="filter-bar" method="GET" action="{{ route('queues.index') }}">
                    <div class="filter-group">
                        <label for="filter-queue">Очередь</label>
                        <select id="filter-queue" name="queue">
                            <option value="">Все очереди</option>
                            @foreach ($monitor['queues'] as $code => $label)
                                <option value="{{ $code }}" @selected($monitor['queueFilter'] === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="filter-group">
                        <label for="filter-status">Статус</label>
                        <select id="filter-status" name="status">
                            <option value="">Все статусы</option>
                            @foreach ($monitor['statuses'] as $code => $label)
                                <option value="{{ $code }}" @selected($monitor['statusFilter'] === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn-secondary">Применить</button>
                    @if ($monitor['queueFilter'] !== '' || $monitor['statusFilter'] !== '')
                        <a class="btn-outline" href="{{ route('queues.index') }}">Сбросить</a>
                    @endif
                </form>
            </search>

            @if ($monitor['logs'] === [])
                <div class="empty-state">
                    За последние {{ $monitor['windowMinutes'] }} минут записей по выбранным условиям нет.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="queue-logs-caption" class="table-wrapper">
                    <table class="logs-table">
                        <caption id="queue-logs-caption">Последние события очередей ({{ count($monitor['logs']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">Время</th>
                                <th scope="col">Очередь</th>
                                <th scope="col">Статус</th>
                                <th scope="col">Проект</th>
                                <th scope="col">Получатель</th>
                                <th scope="col">Детали</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($monitor['logs'] as $entry)
                                @php
                                    [$badgeClass, $badgeIcon] = match ($entry['status']) {
                                        'sent', 'tick_ok' => ['badge-ok', '✅'],
                                        'skipped' => ['badge-muted', '⏭️'],
                                        'retry' => ['badge-warn', '🔄'],
                                        default => ['badge-error', '❌'],
                                    };
                                @endphp
                                <tr>
                                    <th scope="row">{{ $entry['timeShort'] }}</th>
                                    <td>{{ $entry['queueLabel'] }}</td>
                                    <td>
                                        <span class="badge {{ $badgeClass }}">
                                            <span aria-hidden="true">{{ $badgeIcon }}</span>
                                            {{ $entry['statusLabel'] }}
                                        </span>
                                    </td>
                                    <td>{{ $entry['storeLabel'] }}</td>
                                    <td>{{ $entry['userId'] ?? '—' }}</td>
                                    <td>
                                        {{ $entry['summary'] }}
                                        @if ($entry['reference'] !== null)
                                            <span class="ref-code">{{ $entry['reference'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="section" aria-labelledby="pending-heading">
            <div class="section-head">
                <div>
                    <h2 id="pending-heading">Ожидающие задачи в очередях сейчас</h2>
                    <p class="subtext">
                        Автоматизация: {{ $monitor['pending']['automation'] }} (просрочено: {{ $monitor['pending']['automationOverdue'] }}) ·
                        Поддержка: {{ $monitor['pending']['support'] }} ·
                        Объявления: {{ $monitor['pending']['announcement'] }} ·
                        Сервис-бот: {{ $monitor['pending']['service'] }}
                    </p>
                </div>
            </div>

            @if ($monitor['pendingJobs'] === [])
                <div class="empty-state">
                    В очереди автоматизации сейчас нет ожидающих (pending) задач.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="pending-caption" class="table-wrapper">
                    <table class="pending-table">
                        <caption id="pending-caption">Ожидающие задачи автоматизации ({{ count($monitor['pendingJobs']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">План запуска</th>
                                <th scope="col">Событие / действие</th>
                                <th scope="col">Проект</th>
                                <th scope="col">Получатель</th>
                                <th scope="col">Состояние</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($monitor['pendingJobs'] as $job)
                                <tr>
                                    <th scope="row">{{ $job['dueFormatted'] }}</th>
                                    <td>
                                        #{{ $job['ruleId'] }} · {{ $job['ruleEvent'] ?? $job['eventKey'] }} · {{ $job['kind'] }} ({{ $job['locale'] }})
                                        <span class="ref-code">{{ $job['eventKey'] }}</span>
                                    </td>
                                    <td>{{ $job['storeLabel'] }}</td>
                                    <td>{{ $job['userId'] }}</td>
                                    <td>
                                        @if (! $job['ruleEnabled'])
                                            <span class="badge badge-muted"><span aria-hidden="true">⏸️</span> Правило выключено</span>
                                        @elseif ($job['overdue'])
                                            <span class="badge badge-warn"><span aria-hidden="true">⚠️</span> Просрочено, ждёт bot:tick</span>
                                        @else
                                            <span class="badge badge-info"><span aria-hidden="true">⏱️</span> Ждёт времени</span>
                                        @endif
                                        @if ($job['attempts'] > 0)
                                            <span class="ref-code">Попыток: {{ $job['attempts'] }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @php
            $fx = $monitor['currency'];
        @endphp
        <section class="section" aria-labelledby="currency-rates-heading">
            <div class="section-head">
                <div>
                    <h2 id="currency-rates-heading">Конвертер и курсы валют</h2>
                    <p class="subtext">Источник: <code>{{ $fx['endpoint'] }}</code> · расписание: 4 раза в день (каждые 6 ч, <code>bot:sync-currencies</code>)</p>
                </div>
                <div class="dash-nav">
                    <ul>
                        <li>
                            <form method="POST" action="{{ route('currency.sync', array_filter(['queue' => $monitor['queueFilter'], 'status' => $monitor['statusFilter']])) }}">
                                @csrf
                                <button type="submit" class="btn-secondary">
                                    <span aria-hidden="true">🔄</span> Обновить курсы сейчас
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>

            @if (! $fx['configured'])
                <div class="status-banner is-warn" role="alert">
                    <p><span aria-hidden="true">⚠️</span> Не задан <code>CURRENCY_API_KEY</code> в файле <code>.env</code></p>
                    <p>Добавьте <code>CURRENCY_API_KEY=...</code>, чтобы обновлять курсы 4 раза в день и конвертировать полуавтоматические платежи в валюту карты/кошелька.</p>
                </div>
            @elseif ($fx['lastLog'])
                <div class="status-banner {{ $fx['lastLog']['status'] === 'sent' ? 'is-ok' : 'is-warn' }}">
                    <p>
                        @if ($fx['lastLog']['status'] === 'sent')
                            <span aria-hidden="true">✅</span> Синхронизация курсов работает
                        @else
                            <span aria-hidden="true">⚠️</span> Последняя синхронизация завершилась с предупреждением
                        @endif
                    </p>
                    <p>Последняя попытка: <strong>{{ $fx['lastLog']['timeFull'] }}</strong> — {{ $fx['lastLog']['summary'] }}</p>
                </div>
            @endif

            <div class="stat-grid" aria-label="Сводка конвертера валют">
                <div class="stat-card">
                    <span class="stat-label">Курсов в БД</span>
                    <span class="stat-value">{{ $fx['ratesCount'] }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Расписание</span>
                    <span class="stat-value">4× / день</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Ключ CurrencyAPI</span>
                    <span class="stat-value">{{ $fx['configured'] ? 'Задан' : 'Не задан' }}</span>
                </div>
                <div class="stat-card">
                    <span class="stat-label">Обновление БД</span>
                    <span class="stat-value" style="font-size: 1rem">{{ $fx['lastUpdatedFormatted'] ?? '—' }}</span>
                </div>
            </div>

            @if ($fx['logs'] === [])
                <div class="empty-state">
                    Лог обновлений курсов валют пока пуст. Нажмите «Обновить курсы сейчас» или запустите <code>php artisan bot:sync-currencies</code>.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="currency-logs-caption" class="table-wrapper" style="margin-block-end: 1.25rem;">
                    <table class="logs-table">
                        <caption id="currency-logs-caption">Лог обновлений курсов валют ({{ count($fx['logs']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">Дата и время</th>
                                <th scope="col">Статус</th>
                                <th scope="col">Результат</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($fx['logs'] as $log)
                                @php
                                    [$badgeClass, $badgeIcon] = match ($log['status']) {
                                        'sent' => ['badge-ok', '✅'],
                                        'skipped' => ['badge-muted', '⏭️'],
                                        default => ['badge-error', '❌'],
                                    };
                                @endphp
                                <tr>
                                    <th scope="row">{{ $log['timeFull'] }}</th>
                                    <td>
                                        <span class="badge {{ $badgeClass }}">
                                            <span aria-hidden="true">{{ $badgeIcon }}</span>
                                            {{ $log['statusLabel'] }}
                                        </span>
                                    </td>
                                    <td>{{ $log['summary'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($fx['rates'] === [])
                <div class="empty-state">
                    Таблица <code>bot_currency_rates</code> пока пуста.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="currency-rates-caption" class="table-wrapper" style="max-block-size: 20rem; overflow-y: auto;">
                    <table class="logs-table">
                        <caption id="currency-rates-caption">Сохранённые курсы к 1 USD ({{ count($fx['rates']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">Валюта</th>
                                <th scope="col">Курс за 1 USD</th>
                                <th scope="col">Обновлено</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($fx['rates'] as $rate)
                                <tr>
                                    <th scope="row">{{ $rate['code'] }}</th>
                                    <td><code>{{ $rate['rate'] }}</code></td>
                                    <td>{{ $rate['updatedAt'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @else
        <span class="brand">Jogos</span>
        <h1 id="login-heading">Вход в кабинет</h1>
        <p class="lead">Доступ открыт только для зарегистрированных пользователей.</p>

        @if ($errors->any())
            <div id="form-error-summary" class="alert-error" role="alert" tabindex="-1">
                <span role="img" aria-label="Ошибка">❌</span> {{ $errors->first() }}
            </div>
        @endif

        <form id="login-form" method="POST" action="{{ route('login.attempt') }}" aria-labelledby="login-heading">
            @csrf

            <div class="field">
                <label for="email">E-mail <span aria-hidden="true">*</span></label>
                <span id="email-hint" class="hint">Формат: you@example.com</span>
                <input
                    type="email"
                    id="email"
                    name="email"
                    value="{{ old('email') }}"
                    autocomplete="username"
                    spellcheck="false"
                    autocapitalize="none"
                    autocorrect="off"
                    enterkeyhint="next"
                    required
                    aria-describedby="email-hint"
                    aria-invalid="{{ $errors->has('email') ? 'true' : 'false' }}"
                    data-error="email-error"
                >
                <div id="email-error" class="error-msg">
                    <span role="img" aria-label="Ошибка">❌</span> Введите корректный e-mail вида you@example.com.
                </div>
            </div>

            <div class="field">
                <label for="password">Пароль <span aria-hidden="true">*</span></label>
                <div class="password-wrap">
                    <input
                        type="password"
                        id="password"
                        name="password"
                        autocomplete="current-password"
                        enterkeyhint="done"
                        required
                        aria-invalid="{{ $errors->has('password') ? 'true' : 'false' }}"
                        data-error="password-error"
                    >
                    <button
                        type="button"
                        id="toggle-password"
                        class="toggle-btn"
                        aria-pressed="false"
                        aria-controls="password"
                        aria-describedby="toggle-warning"
                        aria-label="Показать пароль"
                    >Показать</button>
                </div>
                <span id="toggle-warning" class="visually-hidden">Внимание: пароль станет видимым на экране.</span>
                <div id="password-error" class="error-msg">
                    <span role="img" aria-label="Ошибка">❌</span> Введите пароль.
                </div>
            </div>

            <div class="check-row">
                <input type="checkbox" id="remember" name="remember" value="1" @checked(old('remember'))>
                <label for="remember">Запомнить меня</label>
            </div>

            <button type="submit" id="login-submit" class="primary">Войти</button>
        </form>

        <p class="note">Учётные записи создаются администратором через консоль сервера.</p>
    @endif
@endsection

@push('scripts')
    @if (! $user)
        <script>
            (() => {
                const form = document.getElementById('login-form');
                if (!form) return;

                const toggleBtn = document.getElementById('toggle-password');
                const passwordInput = document.getElementById('password');
                if (toggleBtn && passwordInput) {
                    toggleBtn.addEventListener('click', () => {
                        const hidden = passwordInput.type === 'password';
                        passwordInput.type = hidden ? 'text' : 'password';
                        toggleBtn.setAttribute('aria-pressed', String(hidden));
                        toggleBtn.setAttribute('aria-label', hidden ? 'Скрыть пароль' : 'Показать пароль');
                        toggleBtn.textContent = hidden ? 'Скрыть' : 'Показать';
                    });
                }

                const summary = document.getElementById('form-error-summary');
                if (summary) summary.focus();

                const linkError = (el, shown) => {
                    const errorId = el.dataset.error;
                    if (!errorId) return;
                    const ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== errorId);
                    if (shown) ids.push(errorId);
                    if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
                    else el.removeAttribute('aria-describedby');
                };

                const announcer = document.createElement('div');
                announcer.setAttribute('aria-live', 'polite');
                announcer.classList.add('visually-hidden');
                document.body.append(announcer);

                let announceTimer;
                let announcedField;
                const flagged = new WeakSet();
                const announced = new WeakSet();

                const spokenText = (node) => {
                    const copy = node.cloneNode(true);
                    copy.querySelectorAll('[aria-hidden="true"]').forEach((n) => n.remove());
                    copy.querySelectorAll('[role="img"][aria-label]').forEach((n) => n.replaceWith(`${n.getAttribute('aria-label')}: `));
                    return copy.textContent.replace(/\s+/g, ' ').trim();
                };

                const announceError = (el) => {
                    const error = document.getElementById(el.dataset.error);
                    if (!error) return;
                    const label = el.labels?.[0] ? `${spokenText(el.labels[0])}: ` : '';
                    clearTimeout(announceTimer);
                    announcer.textContent = '';
                    announcedField = el;
                    announceTimer = setTimeout(() => { announcer.textContent = label + spokenText(error); }, 500);
                };

                const syncAria = (el, announce = false, forceCheck = false) => {
                    if (!el.matches?.('input[data-error]')) return;
                    const invalid = forceCheck ? !el.validity.valid : el.matches(':user-invalid');
                    if (invalid) {
                        if (announce && !announced.has(el)) {
                            announceError(el);
                            announced.add(el);
                        }
                        el.setAttribute('aria-invalid', 'true');
                        linkError(el, true);
                        flagged.add(el);
                    } else if (flagged.has(el) || el.getAttribute('aria-invalid') !== 'true') {
                        el.setAttribute('aria-invalid', 'false');
                        linkError(el, false);
                        flagged.delete(el);
                        announced.delete(el);
                        if (announcedField === el) {
                            clearTimeout(announceTimer);
                            announcer.textContent = '';
                        }
                    }
                };

                if (CSS.supports('selector(:user-invalid)')) {
                    form.addEventListener('blur', (e) => syncAria(e.target, true), true);
                    form.addEventListener('input', (e) => {
                        if (e.target.hasAttribute('aria-invalid')) {
                            flagged.add(e.target);
                            syncAria(e.target);
                        }
                    });
                    form.addEventListener('invalid', (e) => {
                        announced.add(e.target);
                        syncAria(e.target);
                    }, true);
                } else {
                    const dirty = new WeakMap();
                    const updateFallback = (input) => {
                        const valid = input.validity.valid;
                        input.classList.toggle('user-invalid-fallback', !valid);
                        input.classList.toggle('user-valid-fallback', valid);
                        syncAria(input, true, true);
                    };
                    form.addEventListener('blur', (e) => {
                        const input = e.target;
                        if (!input.checkValidity) return;
                        const state = dirty.get(input) || { interacted: false, blurred: false };
                        state.blurred = true;
                        dirty.set(input, state);
                        if (state.interacted) updateFallback(input);
                    }, true);
                    form.addEventListener('input', (e) => {
                        const input = e.target;
                        if (!input.checkValidity) return;
                        const state = dirty.get(input) || { interacted: false, blurred: false };
                        state.interacted = true;
                        dirty.set(input, state);
                        if (state.blurred) updateFallback(input);
                    });
                    form.addEventListener('invalid', (e) => {
                        dirty.set(e.target, { interacted: true, blurred: true });
                        updateFallback(e.target);
                    }, true);
                }

                const submitBtn = document.getElementById('login-submit');
                form.addEventListener('submit', () => {
                    if (submitBtn && form.checkValidity()) {
                        submitBtn.disabled = true;
                    }
                });
            })();
        </script>
    @endif
@endpush

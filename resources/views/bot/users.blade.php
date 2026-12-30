@extends('bot.layout')

@section('title', 'Пользователи · Кабинет · Jogos')
@section('main_class', 'wide')

@section('sidebar')
    @include('bot.partials.sidebar', ['user' => $user, 'section' => $section ?? 'users'])
@endsection

@section('content')
    @php
        $totals = $directory['totals'];
        $type = in_array($directory['typeFilter'], ['authors', 'subscribers', 'web'], true)
            ? $directory['typeFilter']
            : 'authors';
        $hasFilter = $directory['query'] !== '' || ($type === 'subscribers' && $directory['storeFilter'] !== '');
        $tabs = [
            'authors' => ['label' => 'Продавцы и авторы платформы', 'count' => $totals['authors']],
            'subscribers' => ['label' => 'Подписчики и покупатели ботов', 'count' => $totals['subscribers']],
            'web' => ['label' => 'Администраторы', 'count' => $totals['webUsers']],
        ];
    @endphp

    <header class="page-header">
        <div>
            <span class="brand">Пользователи</span>
            <h1 id="users-heading">Зарегистрированные пользователи</h1>
            <p class="subtext">Продавцы платформы, подписчики Telegram-ботов и учётные записи веб-администраторов ({{ $directory['timezone'] }})</p>
        </div>
        <div class="dash-nav">
            <ul>
                <li>
                    <a class="btn-outline" href="{{ route('users.index', array_filter(['type' => $type, 'q' => $directory['query'], 'store' => $type === 'subscribers' ? $directory['storeFilter'] : null])) }}">
                        <span aria-hidden="true">🔄</span> Обновить
                    </a>
                </li>
            </ul>
        </div>
    </header>

    @if (session('gift_status'))
        <div class="alert alert-ok" role="status">{{ session('gift_status') }}</div>
    @endif
    @if (session('gift_error'))
        <div class="alert alert-error" role="alert">{{ session('gift_error') }}</div>
    @endif

    <div class="stat-grid" aria-label="Сводка по пользователям">
        <div class="stat-card">
            <span class="stat-label">Продавцы (авторы)</span>
            <span class="stat-value">{{ $totals['authors'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Подписчики ботов</span>
            <span class="stat-value">{{ $totals['subscribers'] }}</span>
            <span class="subtext">уникальных Telegram ID: {{ $totals['uniqueSubscribers'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Проекты / боты</span>
            <span class="stat-value">{{ $totals['projects'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Веб-администраторы</span>
            <span class="stat-value">{{ $totals['webUsers'] }}</span>
        </div>
    </div>

    <nav aria-label="Разделы пользователей" style="display:flex;flex-wrap:wrap;gap:8px;margin-block:0 1.25rem;padding:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:.85rem;">
        @foreach ($tabs as $tabKey => $tab)
            @php $isActive = $type === $tabKey; @endphp
            <a
                href="{{ route('users.index', array_filter(['type' => $tabKey, 'q' => $directory['query']])) }}"
                @if ($isActive) aria-current="page" @endif
                style="display:inline-flex;align-items:center;gap:8px;padding:.55rem .95rem;border-radius:.65rem;text-decoration:none;font-size:.92rem;font-weight:600;transition:background .15s,color .15s;{{ $isActive ? 'background:var(--brand);color:#fff;box-shadow:0 2px 6px rgb(20 88 79 / 18%);' : 'color:var(--text);background:transparent;' }}"
            >
                <span>{{ $tab['label'] }}</span>
                <span style="display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;padding:0 6px;border-radius:999px;font-size:.78rem;font-weight:700;{{ $isActive ? 'background:rgb(255 255 255 / 22%);color:#fff;' : 'background:#e6f0ed;color:var(--brand);' }}">
                    {{ $tab['count'] }}
                </span>
            </a>
        @endforeach
    </nav>

    <section class="section" aria-labelledby="users-filter-heading">
        <h2 id="users-filter-heading" class="visually-hidden">Фильтр пользователей</h2>
        <search>
            <form class="filter-bar" method="GET" action="{{ route('users.index') }}">
                <input type="hidden" name="type" value="{{ $type }}">
                <div class="filter-group">
                    <label for="users-search">Поиск (ID, имя, @username, e-mail)</label>
                    <input
                        id="users-search"
                        type="search"
                        name="q"
                        value="{{ $directory['query'] }}"
                        placeholder="Например: 700, @alex или email"
                    >
                </div>
                @if ($type === 'subscribers')
                    <div class="filter-group">
                        <label for="users-store">Бот / проект</label>
                        <select id="users-store" name="store">
                            <option value="">Все боты и проекты</option>
                            @foreach ($directory['stores'] as $storeId => $storeLabel)
                                <option value="{{ $storeId }}" @selected($directory['storeFilter'] === (string) $storeId)>{{ $storeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn-secondary">Применить</button>
                @if ($hasFilter)
                    <a class="btn-outline" href="{{ route('users.index', ['type' => $type]) }}">Сбросить</a>
                @endif
            </form>
        </search>
    </section>

    @if ($type === 'authors')
        <section class="section" aria-labelledby="authors-heading">
            <div class="section-head">
                <div>
                    <h2 id="authors-heading">Продавцы и авторы платформы ({{ count($directory['authors']) }})</h2>
                    <p class="subtext">Зарегистрированные продавцы и администраторы управляющего бота</p>
                </div>
            </div>

            @if ($directory['authors'] === [])
                <div class="empty-state">
                    По текущему фильтру зарегистрированные продавцы не найдены.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="authors-caption" class="table-wrapper">
                    <table class="authors-table">
                        <caption id="authors-caption">Зарегистрированные продавцы ({{ count($directory['authors']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">Telegram ID</th>
                                <th scope="col">Пользователь</th>
                                <th scope="col">Роль и статус</th>
                                <th scope="col">Тариф</th>
                                <th scope="col">Подарить подписку</th>
                                <th scope="col">Проекты</th>
                                <th scope="col">Язык / ЧП</th>
                                <th scope="col">Последний вход</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($directory['authors'] as $author)
                                <tr>
                                    <th scope="row">{{ $author['userId'] }}</th>
                                    <td>
                                        <strong>{{ $author['displayName'] }}</strong>
                                        @if ($author['username'] !== null)
                                            <span class="ref-code">{{ $author['username'] }}</span>
                                        @endif
                                        @if ($author['email'] !== null)
                                            <span class="ref-code">{{ $author['email'] }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge {{ $author['isPlatformAdmin'] ? 'badge-info' : 'badge-muted' }}">
                                            {{ $author['isPlatformAdmin'] ? 'Админ платформы' : 'Продавец' }}
                                        </span>
                                        <span class="ref-code">
                                            {{ $author['active'] ? 'Активен в боте' : 'Ожидает /start' }}
                                        </span>
                                    </td>
                                    <td>
                                        <span class="badge {{ $author['planSlug'] === 'free' ? 'badge-muted' : 'badge-ok' }}">
                                            {{ $author['planName'] }}
                                        </span>
                                        @if ($author['isGifted'])
                                            <span class="ref-code">Подарок</span>
                                        @endif
                                        @if ($author['periodEndFormatted'] !== null)
                                            <span class="ref-code">до {{ $author['periodEndFormatted'] }}</span>
                                        @endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('users.gift-plan', $author['userId']) }}" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;min-width:220px;">
                                            @csrf
                                            <select name="plan_id" aria-label="Тариф для {{ $author['userId'] }}" style="padding:4px 6px;border-radius:6px;border:1px solid #d1d5db;font-size:12px;">
                                                @foreach ($directory['plans'] as $plan)
                                                    <option value="{{ $plan['id'] }}" @selected($plan['slug'] === $author['planSlug'])>{{ $plan['name'] }}</option>
                                                @endforeach
                                            </select>
                                            <select name="duration_preset" aria-label="Срок подписки" style="padding:4px 6px;border-radius:6px;border:1px solid #d1d5db;font-size:12px;">
                                                <option value="7">7 дней</option>
                                                <option value="14">14 дней</option>
                                                <option value="30" selected>30 дней</option>
                                                <option value="90">90 дней</option>
                                                <option value="180">180 дней</option>
                                                <option value="365">365 дней</option>
                                                <option value="forever">Навсегда</option>
                                                <option value="custom">Своё (дней)</option>
                                            </select>
                                            <input type="number" name="duration_days" min="1" max="3650" placeholder="Дни" aria-label="Количество дней" style="width:64px;padding:4px 6px;border-radius:6px;border:1px solid #d1d5db;font-size:12px;">
                                            <button type="submit" class="btn-secondary" style="padding:4px 10px;font-size:12px;">🎁 Подарить</button>
                                        </form>
                                    </td>
                                    <td>
                                        @if ($author['projects'] === [])
                                            <span class="subtext">Нет проектов</span>
                                        @else
                                            <ul class="pill-list">
                                                @foreach ($author['projects'] as $projectTitle)
                                                    <li class="pill-item">{{ $projectTitle }}</li>
                                                @endforeach
                                            </ul>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $author['lang'] }}
                                        <span class="ref-code">{{ $author['timezone'] }}</span>
                                    </td>
                                    <td>{{ $author['seenFormatted'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    @if ($type === 'subscribers')
        <section class="section" aria-labelledby="subscribers-heading">
            <div class="section-head">
                <div>
                    <h2 id="subscribers-heading">Подписчики и покупатели ботов ({{ $directory['subscribersMatchingTotal'] }})</h2>
                    <p class="subtext">Показаны до 100 последних записей из ботов и проектов</p>
                </div>
            </div>

            @if ($directory['subscribers'] === [])
                <div class="empty-state">
                    По текущему фильтру подписчики не найдены.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="subscribers-caption" class="table-wrapper">
                    <table class="subscribers-table">
                        <caption id="subscribers-caption">Подписчики ботов ({{ count($directory['subscribers']) }} из {{ $directory['subscribersMatchingTotal'] }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">Telegram ID</th>
                                <th scope="col">Подписчик</th>
                                <th scope="col">Бот / проект</th>
                                <th scope="col">Доступы</th>
                                <th scope="col">Язык / ЧП</th>
                                <th scope="col">Запуск (/start)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($directory['subscribers'] as $sub)
                                <tr>
                                    <th scope="row">{{ $sub['userId'] }}</th>
                                    <td>
                                        <strong>{{ $sub['displayName'] }}</strong>
                                        @if ($sub['username'] !== null)
                                            <span class="ref-code">{{ $sub['username'] }}</span>
                                        @endif
                                        @if ($sub['email'] !== null)
                                            <span class="ref-code">{{ $sub['email'] }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $sub['storeLabel'] }}</td>
                                    <td>
                                        <span class="badge {{ ($sub['subscriptionsCount'] + $sub['grantsCount']) > 0 ? 'badge-ok' : 'badge-muted' }}">
                                            Подписок: {{ $sub['subscriptionsCount'] }} · Курсов: {{ $sub['grantsCount'] }}
                                        </span>
                                    </td>
                                    <td>
                                        {{ $sub['lang'] }}
                                        <span class="ref-code">{{ $sub['timezone'] }}</span>
                                    </td>
                                    <td>{{ $sub['startedAtFormatted'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    @if ($type === 'web')
        <section class="section" aria-labelledby="web-users-heading">
            <div class="section-head">
                <div>
                    <h2 id="web-users-heading">Администраторы веб-панели ({{ count($directory['webUsers']) }})</h2>
                    <p class="subtext">Учётные записи с доступом к веб-интерфейсу · добавление: <code>php artisan bot:user &lt;email&gt;</code></p>
                </div>
            </div>

            @if ($directory['webUsers'] === [])
                <div class="empty-state">
                    По текущему фильтру веб-администраторы не найдены.
                </div>
            @else
                <div tabindex="0" role="region" aria-labelledby="web-users-caption" class="table-wrapper">
                    <table class="web-users-table">
                        <caption id="web-users-caption">Зарегистрированные веб-пользователи ({{ count($directory['webUsers']) }})</caption>
                        <thead>
                            <tr>
                                <th scope="col">ID</th>
                                <th scope="col">Имя</th>
                                <th scope="col">E-mail</th>
                                <th scope="col">Регистрация</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($directory['webUsers'] as $webUser)
                                <tr>
                                    <th scope="row">#{{ $webUser['id'] }}</th>
                                    <td>
                                        {{ $webUser['name'] }}
                                        @if ($webUser['isCurrent'])
                                            <span class="badge badge-ok">Вы</span>
                                        @endif
                                    </td>
                                    <td><code>{{ $webUser['email'] }}</code></td>
                                    <td>{{ $webUser['createdAtFormatted'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif
@endsection

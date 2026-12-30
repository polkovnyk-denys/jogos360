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
                                <th scope="col">Тарифный план</th>
                                <th scope="col">Проекты</th>
                                <th scope="col">Язык / ЧП</th>
                                <th scope="col">Последний вход</th>
                                <th scope="col" style="width:56px;text-align:center;">Действие</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($directory['authors'] as $author)
                                <tr>
                                    <th scope="row">
                                        <a href="{{ route('users.show', $author['userId']) }}" style="color:var(--brand);text-decoration:none;font-weight:700;">
                                            {{ $author['userId'] }}
                                        </a>
                                    </th>
                                    <td>
                                        <a href="{{ route('users.show', $author['userId']) }}" style="color:var(--text);text-decoration:none;">
                                            <strong>{{ $author['displayName'] }}</strong>
                                        </a>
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
                                        @php $projectsCount = count($author['projects']); @endphp
                                        @if ($projectsCount === 0)
                                            <span class="badge badge-muted">0</span>
                                        @else
                                            <a
                                                href="{{ route('users.show', $author['userId']) }}#seller-bots-heading"
                                                class="badge badge-info"
                                                style="text-decoration:none;"
                                                title="Открыть список проектов ({{ $projectsCount }})"
                                            >
                                                {{ $projectsCount }}
                                            </a>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $author['lang'] }}
                                        <span class="ref-code">{{ $author['timezone'] }}</span>
                                    </td>
                                    <td>{{ $author['seenFormatted'] }}</td>
                                    <td style="text-align:center;">
                                        <button
                                            type="button"
                                            class="btn-outline"
                                            aria-label="Действия для {{ $author['displayName'] }}"
                                            aria-haspopup="menu"
                                            aria-expanded="false"
                                            style="width:36px;height:36px;padding:0;display:inline-flex;align-items:center;justify-content:center;font-size:1.15rem;line-height:1;"
                                            data-row-menu-btn
                                            data-user-id="{{ $author['userId'] }}"
                                            data-user-name="{{ $author['displayName'] }}{{ $author['username'] ? ' ('.$author['username'].')' : '' }}"
                                            data-plan-slug="{{ $author['planSlug'] }}"
                                            data-action="{{ route('users.gift-plan', $author['userId']) }}"
                                            data-profile-url="{{ route('users.show', $author['userId']) }}"
                                        >
                                            ⋯
                                        </button>
                                    </td>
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
                                <th scope="col" style="text-align:center;">Подписок</th>
                                <th scope="col" style="text-align:center;">Ресурсов</th>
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
                                    <td style="text-align:center;">
                                        <span class="badge {{ $sub['subscriptionsCount'] > 0 ? 'badge-ok' : 'badge-muted' }}">
                                            {{ $sub['subscriptionsCount'] }}
                                        </span>
                                    </td>
                                    <td style="text-align:center;">
                                        <span class="badge {{ $sub['grantsCount'] > 0 ? 'badge-ok' : 'badge-muted' }}">
                                            {{ $sub['grantsCount'] }}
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

    @if ($type === 'authors')
        <dialog id="assign-plan-modal" aria-labelledby="assign-plan-title" style="padding:0;border:1px solid var(--border);border-radius:1rem;max-width:460px;width:calc(100% - 2rem);box-shadow:0 24px 60px rgb(23 39 42 / 22%);color:var(--text);">
            <form method="POST" id="assign-plan-form" action="" style="padding:1.5rem;">
                @csrf
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:1.1rem;">
                    <div>
                        <h3 id="assign-plan-title" style="margin:0 0 4px;font-size:1.2rem;">Присвоить тарифный план</h3>
                        <p id="assign-plan-user" class="subtext" style="margin:0;"></p>
                    </div>
                    <button type="button" data-close-plan-modal aria-label="Закрыть" style="border:none;background:#eef4f2;color:var(--text);width:32px;height:32px;border-radius:999px;cursor:pointer;font-size:1.1rem;line-height:1;">×</button>
                </div>

                <div class="field" style="margin-bottom:1rem;">
                    <label for="modal-plan-id">Тарифный план</label>
                    <select id="modal-plan-id" name="plan_id" required style="width:100%;min-height:44px;padding:.5rem .75rem;border:1px solid #6b7f7b;border-radius:.65rem;font:inherit;">
                        @foreach ($directory['plans'] as $plan)
                            <option value="{{ $plan['id'] }}" data-slug="{{ $plan['slug'] }}">
                                {{ $plan['name'] }}
                                @if ((int) $plan['monthly_price_cents'] > 0)
                                    — ${{ number_format((int) $plan['monthly_price_cents'] / 100, 0) }}/мес
                                @endif
                            </option>
                        @endforeach
                    </select>
                </div>

                <fieldset style="margin:0 0 1rem;padding:0;border:none;">
                    <legend style="font-weight:600;margin-bottom:.5rem;">Срок действия</legend>
                    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:.75rem;">
                        <label style="display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid var(--border);border-radius:.55rem;cursor:pointer;font-weight:500;font-size:.9rem;">
                            <input type="radio" name="duration_mode" value="days" checked> В днях
                        </label>
                        <label style="display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid var(--border);border-radius:.55rem;cursor:pointer;font-weight:500;font-size:.9rem;">
                            <input type="radio" name="duration_mode" value="date"> До даты
                        </label>
                        <label style="display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px solid var(--border);border-radius:.55rem;cursor:pointer;font-weight:500;font-size:.9rem;">
                            <input type="radio" name="duration_mode" value="forever"> Навсегда
                        </label>
                    </div>

                    <div id="duration-days-panel" style="display:flex;flex-direction:column;gap:8px;">
                        <div style="display:flex;flex-wrap:wrap;gap:6px;">
                            @foreach ([7, 14, 30, 90, 180, 365] as $preset)
                                <button type="button" data-days-preset="{{ $preset }}" style="padding:5px 10px;border:1px solid var(--border);border-radius:.5rem;background:var(--surface-alt);color:var(--text);font-size:.85rem;font-weight:600;cursor:pointer;">
                                    {{ $preset }} дн.
                                </button>
                            @endforeach
                        </div>
                        <input id="modal-duration-days" type="number" name="duration_days" min="1" max="3650" value="30" placeholder="Количество дней" style="width:100%;min-height:44px;padding:.5rem .75rem;border:1px solid #6b7f7b;border-radius:.65rem;font:inherit;">
                    </div>

                    <div id="duration-date-panel" hidden>
                        <input id="modal-expires-date" type="date" name="expires_date" min="{{ date('Y-m-d', strtotime('+1 day')) }}" style="width:100%;min-height:44px;padding:.5rem .75rem;border:1px solid #6b7f7b;border-radius:.65rem;font:inherit;">
                    </div>
                </fieldset>

                <div class="field" style="margin-bottom:1.25rem;">
                    <label for="modal-plan-note">Комментарий (необязательно)</label>
                    <input id="modal-plan-note" type="text" name="note" maxlength="200" placeholder="Например: подарок за участие в бета-тесте" style="min-height:44px;">
                </div>

                <div style="display:flex;justify-content:flex-end;gap:8px;">
                    <button type="button" class="btn-outline" data-close-plan-modal>Отмена</button>
                    <button type="submit" class="btn-secondary">Сохранить тариф</button>
                </div>
            </form>
        </dialog>

        <div id="row-action-menu" role="menu" hidden style="position:fixed;z-index:1000;min-width:190px;padding:6px;background:var(--surface);border:1px solid var(--border);border-radius:.75rem;box-shadow:0 12px 32px rgb(23 39 42 / 16%);display:flex;flex-direction:column;gap:2px;">
            <button type="button" role="menuitem" id="row-menu-assign-plan" style="display:flex;align-items:center;gap:8px;width:100%;padding:.55rem .75rem;border:none;border-radius:.5rem;background:transparent;color:var(--text);font:inherit;font-size:.9rem;font-weight:500;text-align:left;cursor:pointer;">
                💳 Присвоить тариф
            </button>
            <a role="menuitem" id="row-menu-open-profile" href="#" style="display:flex;align-items:center;gap:8px;width:100%;padding:.55rem .75rem;border-radius:.5rem;color:var(--text);text-decoration:none;font-size:.9rem;font-weight:500;">
                👤 Открыть профиль
            </a>
        </div>

        <style>
            #assign-plan-modal::backdrop {
                background: rgb(23 39 42 / 48%);
                backdrop-filter: blur(2px);
            }
            #row-action-menu[hidden] {
                display: none !important;
            }
            #row-action-menu button:hover,
            #row-action-menu a:hover {
                background: var(--surface-alt);
                color: var(--brand);
            }
        </style>

        <script>
            (() => {
                const dialog = document.getElementById('assign-plan-modal');
                const menu = document.getElementById('row-action-menu');
                if (!dialog || !menu) return;
                const form = document.getElementById('assign-plan-form');
                const userLabel = document.getElementById('assign-plan-user');
                const planSelect = document.getElementById('modal-plan-id');
                const daysPanel = document.getElementById('duration-days-panel');
                const datePanel = document.getElementById('duration-date-panel');
                const daysInput = document.getElementById('modal-duration-days');
                const dateInput = document.getElementById('modal-expires-date');
                const radios = form.querySelectorAll('input[name="duration_mode"]');
                const assignItem = document.getElementById('row-menu-assign-plan');
                const profileItem = document.getElementById('row-menu-open-profile');
                let activeBtn = null;

                const syncMode = () => {
                    const mode = form.querySelector('input[name="duration_mode"]:checked')?.value || 'days';
                    daysPanel.hidden = mode !== 'days';
                    datePanel.hidden = mode !== 'date';
                    daysInput.required = mode === 'days';
                    dateInput.required = mode === 'date';
                };

                const closeMenu = () => {
                    menu.hidden = true;
                    if (activeBtn) {
                        activeBtn.setAttribute('aria-expanded', 'false');
                        activeBtn = null;
                    }
                };

                const openPlanModal = (btn) => {
                    form.action = btn.dataset.action;
                    userLabel.textContent = `${btn.dataset.userName} · ID ${btn.dataset.userId}`;
                    const slug = btn.dataset.planSlug;
                    const opt = Array.from(planSelect.options).find((o) => o.dataset.slug === slug);
                    if (opt) planSelect.value = opt.value;
                    form.querySelector('input[name="duration_mode"][value="days"]').checked = true;
                    daysInput.value = '30';
                    dateInput.value = '';
                    syncMode();
                    dialog.showModal();
                };

                radios.forEach((r) => r.addEventListener('change', syncMode));

                form.querySelectorAll('[data-days-preset]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        daysInput.value = btn.dataset.daysPreset;
                    });
                });

                document.querySelectorAll('[data-row-menu-btn]').forEach((btn) => {
                    btn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        if (activeBtn === btn && !menu.hidden) {
                            closeMenu();
                            return;
                        }
                        if (activeBtn) activeBtn.setAttribute('aria-expanded', 'false');
                        activeBtn = btn;
                        btn.setAttribute('aria-expanded', 'true');
                        profileItem.href = btn.dataset.profileUrl;
                        menu.hidden = false;
                        const rect = btn.getBoundingClientRect();
                        const menuW = menu.offsetWidth || 190;
                        const left = Math.max(8, Math.min(rect.right - menuW, window.innerWidth - menuW - 8));
                        const top = Math.min(rect.bottom + 6, window.innerHeight - menu.offsetHeight - 8);
                        menu.style.left = `${left}px`;
                        menu.style.top = `${top}px`;
                    });
                });

                assignItem.addEventListener('click', () => {
                    const targetBtn = activeBtn;
                    closeMenu();
                    if (targetBtn) openPlanModal(targetBtn);
                });

                document.addEventListener('click', (e) => {
                    if (!menu.hidden && !menu.contains(e.target)) closeMenu();
                });

                document.addEventListener('keydown', (e) => {
                    if (e.key === 'Escape') closeMenu();
                });

                window.addEventListener('scroll', closeMenu, { passive: true });
                window.addEventListener('resize', closeMenu);

                dialog.querySelectorAll('[data-close-plan-modal]').forEach((btn) => {
                    btn.addEventListener('click', () => dialog.close());
                });

                dialog.addEventListener('click', (e) => {
                    if (e.target === dialog) dialog.close();
                });
            })();
        </script>
    @endif
@endsection

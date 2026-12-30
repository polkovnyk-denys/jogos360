@extends('bot.layout')

@section('title', 'Продавец '.$seller['userId'].' · Кабинет · Jogos')
@section('main_class', 'wide')

@section('sidebar')
    @include('bot.partials.sidebar', ['user' => $user, 'section' => $section ?? 'users'])
@endsection

@section('content')
    @php
        $plan = $seller['plan'];
        $totals = $seller['totals'];
    @endphp

    <header class="page-header">
        <div>
            <a href="{{ route('users.index', ['type' => 'authors']) }}" class="brand" style="text-decoration:none;">← Продавцы и авторы</a>
            <h1 id="seller-heading">
                {{ $seller['displayName'] }}
                @if ($seller['username'])
                    <span style="font-size:1.1rem;font-weight:500;color:var(--muted);">{{ $seller['username'] }}</span>
                @endif
            </h1>
            <p class="subtext">
                Telegram ID: <strong>{{ $seller['userId'] }}</strong>
                @if ($seller['email']) · {{ $seller['email'] }} @endif
                · Язык: {{ $seller['lang'] }} ({{ $seller['userTimezone'] }})
                · Последний вход: {{ $seller['seenFormatted'] }}
            </p>
        </div>
        <div class="dash-nav">
            <ul>
                <li>
                    <span class="badge {{ $seller['isPlatformAdmin'] ? 'badge-info' : 'badge-muted' }}" style="padding:.45rem .85rem;font-size:.86rem;">
                        {{ $seller['isPlatformAdmin'] ? 'Админ платформы' : 'Продавец' }}
                    </span>
                </li>
            </ul>
        </div>
    </header>

    @if (session('message_status'))
        <div class="alert alert-ok" role="status">{{ session('message_status') }}</div>
    @endif
    @if (session('message_error'))
        <div class="alert alert-error" role="alert">{{ session('message_error') }}</div>
    @endif

    <div class="stat-grid" aria-label="Сводка по продавцу">
        <div class="stat-card">
            <span class="stat-label" style="display:block;margin-bottom:4px;">Тарифный план</span>
            <span class="stat-value" style="display:block;font-size:1.4rem;">
                {{ $plan['name'] }}
                @if ($plan['isGifted'])
                    <span class="badge badge-ok" style="font-size:.72rem;vertical-align:middle;">Подарок</span>
                @endif
            </span>
            @if ($plan['pendingPlanName'] !== null)
                <span class="subtext" style="display:block;margin-top:6px;">→ {{ $plan['pendingPlanName'] }}: {{ $plan['resetFormatted'] }}</span>
            @else
                <span class="subtext" style="display:block;margin-top:6px;">{{ $plan['resetFormatted'] }}</span>
            @endif
        </div>
        <div class="stat-card">
            <span class="stat-label" style="display:block;margin-bottom:4px;">Оборот / лимит продаж</span>
            <span class="stat-value" style="display:block;font-size:1.35rem;">{{ $plan['revenueFormatted'] }}</span>
            <span class="subtext" style="display:block;margin-top:6px;">
                @if ($plan['isUnlimited'])
                    Без лимита
                @else
                    Осталось: {{ $plan['remainingFormatted'] }}
                @endif
            </span>
            @if (! $plan['isUnlimited'])
                <div style="margin-top:10px;height:6px;border-radius:999px;background:#e6f0ed;overflow:hidden;">
                    <div style="height:100%;width:{{ $plan['percent'] }}%;background:{{ $plan['percent'] >= 90 ? '#b42318' : ($plan['percent'] >= 70 ? '#d97706' : 'var(--brand)') }};border-radius:999px;"></div>
                </div>
            @endif
        </div>
        <div class="stat-card">
            <span class="stat-label" style="display:block;margin-bottom:4px;">Нажатий /start (в ботах)</span>
            <span class="stat-value" style="display:block;">{{ $totals['starts'] }}</span>
            <span class="subtext" style="display:block;margin-top:6px;">Проектов: {{ $totals['projects'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label" style="display:block;margin-bottom:4px;">Продажи / покупки</span>
            <span class="stat-value" style="display:block;">{{ $totals['sales'] }}</span>
            <span class="subtext" style="display:block;margin-top:6px;">Продаж сделано: {{ $totals['sales'] }}<br>Покупок как клиент: {{ $totals['purchasesAsBuyer'] }}</span>
        </div>
    </div>

    <section class="section" aria-labelledby="seller-message-heading">
        <details @if ($errors->has('message')) open @endif class="seller-msg-details" style="border:1px solid var(--border);border-radius:.85rem;background:var(--surface);overflow:hidden;">
            <summary style="padding:1rem 1.25rem;cursor:pointer;display:flex;justify-content:space-between;align-items:center;gap:12px;list-style:none;">
                <div>
                    <h2 id="seller-message-heading" style="margin:0;font-size:1.12rem;">Написать автору через бот</h2>
                    <p class="subtext" style="margin:4px 0 0;">Сообщение будет отправлено пользователю {{ $seller['userId'] }} от имени главного бота платформы</p>
                </div>
                <span class="seller-msg-chevron" aria-hidden="true" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:999px;background:var(--surface-alt);border:1px solid var(--border);color:var(--brand);font-size:.9rem;flex-shrink:0;transition:transform .2s;">▾</span>
            </summary>
            <div style="border-top:1px solid var(--border);padding:1.1rem 1.25rem;background:var(--surface-alt);">
                <form method="POST" action="{{ route('users.message', $seller['userId']) }}" style="display:flex;flex-direction:column;gap:.75rem;width:100%;">
                    @csrf
                    <div class="field" style="margin:0;width:100%;">
                        <label for="seller-message-text">Текст сообщения</label>
                        <textarea
                            id="seller-message-text"
                            name="message"
                            rows="4"
                            maxlength="4000"
                            required
                            placeholder="Введите сообщение для автора..."
                            style="width:100%;padding:.7rem .85rem;font:inherit;color:var(--text);background:var(--surface);border:1px solid #6b7f7b;border-radius:.65rem;resize:vertical;"
                        >{{ old('message') }}</textarea>
                        @error('message')
                            <span class="hint" style="color:var(--error);">{{ $message }}</span>
                        @enderror
                    </div>
                    <div>
                        <button type="submit" class="btn-secondary">✉️ Отправить в Telegram</button>
                    </div>
                </form>
            </div>
        </details>
    </section>
    <style>
        .seller-msg-details summary::-webkit-details-marker { display: none; }
        .seller-msg-details[open] .seller-msg-chevron { transform: rotate(180deg); }
    </style>

    <section class="section" aria-labelledby="seller-bots-heading">
        <div class="section-head">
            <div>
                <h2 id="seller-bots-heading">Подключённые боты и проекты ({{ count($seller['projects']) }})</h2>
                <p class="subtext">Статистика по запускам /start, продажам, валютам и платёжным системам</p>
            </div>
        </div>

        @if ($seller['projects'] === [])
            <div class="empty-state">У этого продавца пока нет подключённых ботов или проектов.</div>
        @else
            <div style="display:grid;gap:1rem;">
                @foreach ($seller['projects'] as $project)
                    <div style="border:1px solid var(--border);border-radius:.9rem;padding:1.25rem;background:var(--surface);">
                        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:1rem;">
                            <div>
                                <h3 style="margin:0;font-size:1.12rem;">
                                    {{ $project['title'] }}
                                    @if ($project['botUsername'])
                                        <span style="color:var(--brand);font-weight:600;font-size:.95rem;">{{ $project['botUsername'] }}</span>
                                    @endif
                                </h3>
                                <span class="subtext">ID проекта: #{{ $project['id'] }} · Продуктов: {{ $project['productsCount'] }}</span>
                            </div>
                            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                <span class="badge {{ $project['enabled'] ? 'badge-ok' : 'badge-error' }}" style="{{ $project['enabled'] ? '' : 'background:var(--error-bg);color:var(--error);' }}">
                                    {{ $project['enabled'] ? 'Активен' : 'Заблокирован' }}
                                </span>
                                @if ($project['enabled'])
                                    <button
                                        type="button"
                                        class="btn-outline"
                                        style="padding:.35rem .7rem;font-size:.82rem;border-color:#fca5a5;color:var(--error);"
                                        data-open-block-modal
                                        data-project-title="{{ $project['title'] }}{{ $project['botUsername'] ? ' ('.$project['botUsername'].')' : '' }}"
                                        data-action="{{ route('users.project.toggle-block', [$seller['userId'], $project['id']]) }}"
                                    >
                                        🚫 Заблокировать бота
                                    </button>
                                @else
                                    <form method="POST" action="{{ route('users.project.toggle-block', [$seller['userId'], $project['id']]) }}" style="display:inline;">
                                        @csrf
                                        <input type="hidden" name="notify_owner" value="1">
                                        <button type="submit" class="btn-outline" style="padding:.35rem .7rem;font-size:.82rem;border-color:#86efac;color:var(--valid);">
                                            ✅ Разблокировать
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>

                        @if (! $project['enabled'] && ! empty($project['blockReason']))
                            <div style="margin-bottom:1rem;padding:.65rem .85rem;border-radius:.6rem;background:var(--error-bg);border:1px solid #fecaca;color:var(--error);font-size:.88rem;">
                                <strong>Причина блокировки:</strong> {{ $project['blockReason'] }}
                            </div>
                        @endif

                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:.75rem;margin-bottom:1rem;">
                            <div style="background:var(--surface-alt);border:1px solid var(--border);border-radius:.65rem;padding:.75rem;">
                                <div class="subtext" style="font-size:.8rem;">Нажали /start</div>
                                <div style="font-size:1.25rem;font-weight:700;">{{ $project['startsCount'] }}</div>
                            </div>
                            <div style="background:var(--surface-alt);border:1px solid var(--border);border-radius:.65rem;padding:.75rem;">
                                <div class="subtext" style="font-size:.8rem;">Сделано продаж</div>
                                <div style="font-size:1.25rem;font-weight:700;">{{ $project['salesCount'] }}</div>
                            </div>
                            <div style="background:var(--surface-alt);border:1px solid var(--border);border-radius:.65rem;padding:.75rem;">
                                <div class="subtext" style="font-size:.8rem;">Подписок продано</div>
                                <div style="font-size:1.25rem;font-weight:700;">{{ $project['subscriptionsSold'] }}</div>
                            </div>
                            <div style="background:var(--surface-alt);border:1px solid var(--border);border-radius:.65rem;padding:.75rem;">
                                <div class="subtext" style="font-size:.8rem;">Оплачено (транзакций)</div>
                                <div style="font-size:1.25rem;font-weight:700;">{{ $project['confirmedTxCount'] }}</div>
                            </div>
                        </div>

                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1rem;">
                            <div>
                                <div style="font-weight:600;font-size:.88rem;margin-bottom:.4rem;">Используемые валюты</div>
                                @if ($project['currencies'] === [])
                                    <span class="subtext">Не настроены</span>
                                @else
                                    <ul class="pill-list">
                                        @foreach ($project['currencies'] as $cur)
                                            <li class="pill-item">{{ $cur }}</li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>

                            <div>
                                <div style="font-weight:600;font-size:.88rem;margin-bottom:.4rem;">Подключённые платёжные системы</div>
                                @if ($project['paymentSystems'] === [])
                                    <span class="subtext">Не подключены</span>
                                @else
                                    <ul class="pill-list">
                                        @foreach ($project['paymentSystems'] as $ps)
                                            <li class="pill-item">
                                                <strong>{{ $ps['title'] }}</strong>
                                                <span style="color:var(--muted);">({{ $ps['provider'] }})</span>
                                                @if ($ps['currencies'] !== [])
                                                    — {{ implode(', ', $ps['currencies']) }}
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="section" aria-labelledby="seller-history-heading">
        <div class="section-head">
            <div>
                <h2 id="seller-history-heading">История изменений тарифа</h2>
                <p class="subtext">Последние 10 событий по подписке продавца</p>
            </div>
        </div>

        @if ($seller['history'] === [])
            <div class="empty-state">История изменений тарифа пока пуста.</div>
        @else
            <div tabindex="0" role="region" aria-labelledby="seller-history-caption" class="table-wrapper">
                <table>
                    <caption id="seller-history-caption">История тарифов ({{ count($seller['history']) }})</caption>
                    <thead>
                        <tr>
                            <th scope="col">Дата</th>
                            <th scope="col">Действие</th>
                            <th scope="col">Переход</th>
                            <th scope="col">Комментарий</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($seller['history'] as $item)
                            <tr>
                                <td>{{ $item['createdAt'] }}</td>
                                <td><span class="badge badge-muted">{{ $item['action'] }}</span></td>
                                <td>{{ $item['fromPlan'] }} → <strong>{{ $item['toPlan'] }}</strong></td>
                                <td>{{ $item['note'] !== '' ? $item['note'] : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <dialog id="block-bot-modal" aria-labelledby="block-bot-title" style="padding:0;border:1px solid var(--border);border-radius:1rem;max-width:460px;width:calc(100% - 2rem);box-shadow:0 24px 60px rgb(23 39 42 / 22%);color:var(--text);">
        <form method="POST" id="block-bot-form" action="" style="padding:1.5rem;">
            @csrf
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:1rem;">
                <div>
                    <h3 id="block-bot-title" style="margin:0 0 4px;font-size:1.15rem;color:var(--error);">Заблокировать бота</h3>
                    <p id="block-bot-name" class="subtext" style="margin:0;"></p>
                </div>
                <button type="button" data-close-block-modal aria-label="Закрыть" style="border:none;background:#eef4f2;color:var(--text);width:32px;height:32px;border-radius:999px;cursor:pointer;font-size:1.1rem;line-height:1;">×</button>
            </div>
            <p class="subtext" style="margin:0 0 1rem;font-size:.9rem;">
                Бот перестанет принимать обновления и обслуживать покупателей до разблокировки. Данные и токен сохраняются.
            </p>
            <div class="field" style="margin-bottom:.85rem;">
                <label for="block-bot-reason">Причина блокировки</label>
                <textarea id="block-bot-reason" name="reason" rows="3" maxlength="500" placeholder="Например: продажа запрещённых товаров" style="width:100%;padding:.6rem .75rem;border:1px solid #6b7f7b;border-radius:.65rem;font:inherit;resize:vertical;"></textarea>
            </div>
            <label style="display:flex;align-items:center;gap:8px;margin-bottom:1.25rem;font-weight:500;font-size:.9rem;cursor:pointer;">
                <input type="checkbox" name="notify_owner" value="1" checked>
                Уведомить продавца через Telegram
            </label>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="btn-outline" data-close-block-modal>Отмена</button>
                <button type="submit" style="padding:.6rem 1rem;border:none;border-radius:.65rem;background:var(--error);color:#fff;font:inherit;font-weight:600;cursor:pointer;">🚫 Заблокировать</button>
            </div>
        </form>
    </dialog>
    <style>
        #block-bot-modal::backdrop {
            background: rgb(23 39 42 / 48%);
            backdrop-filter: blur(2px);
        }
    </style>
    <script>
        (() => {
            const dialog = document.getElementById('block-bot-modal');
            if (!dialog) return;
            const form = document.getElementById('block-bot-form');
            const nameEl = document.getElementById('block-bot-name');
            const reasonEl = document.getElementById('block-bot-reason');

            document.querySelectorAll('[data-open-block-modal]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    form.action = btn.dataset.action;
                    nameEl.textContent = btn.dataset.projectTitle;
                    reasonEl.value = '';
                    dialog.showModal();
                });
            });
            dialog.querySelectorAll('[data-close-block-modal]').forEach((btn) => {
                btn.addEventListener('click', () => dialog.close());
            });
            dialog.addEventListener('click', (e) => {
                if (e.target === dialog) dialog.close();
            });
        })();
    </script>
@endsection

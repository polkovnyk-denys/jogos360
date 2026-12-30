@extends('bot.layout')

@section('title', 'Поддержка · Кабинет · Jogos')
@section('main_class', 'wide')

@section('sidebar')
    @include('bot.partials.sidebar', ['user' => $user, 'section' => $section ?? 'support'])
@endsection

@section('content')
    @php
        $totals = $support['totals'];
        $tab = $support['tab'];
        $status = $support['status'];
        $hasFilter = $status !== 'all' || $support['query'] !== '' || ($tab === 'stores' && $support['storeFilter'] !== '');
        $tabs = [
            'stores' => ['label' => 'Обращения к продавцам', 'count' => $totals['storeTotal']],
            'platform' => ['label' => 'Поддержка платформы (ИИ / менеджеры)', 'count' => $totals['platformTotal']],
        ];
    @endphp

    <header class="page-header">
        <div>
            <span class="brand">Поддержка</span>
            <h1 id="support-heading">Обращения и переписки</h1>
            <p class="subtext">Просмотр всех тикетов клиентов к продавцам и обращений в поддержку платформы ({{ $support['timezone'] }})</p>
        </div>
        <div class="dash-nav">
            <ul>
                <li>
                    <a class="btn-outline" href="{{ route('support.index', array_filter(['tab' => $tab, 'status' => $status !== 'all' ? $status : null, 'store' => $tab === 'stores' ? $support['storeFilter'] : null, 'q' => $support['query']])) }}">
                        <span aria-hidden="true">🔄</span> Обновить
                    </a>
                </li>
            </ul>
        </div>
    </header>

    <div class="stat-grid" aria-label="Сводка по поддержке">
        <div class="stat-card">
            <span class="stat-label">Открыто у продавцов</span>
            <span class="stat-value">{{ $totals['storeOpen'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Всего у продавцов</span>
            <span class="stat-value">{{ $totals['storeTotal'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Открыто в платформе</span>
            <span class="stat-value">{{ $totals['platformOpen'] }}</span>
        </div>
        <div class="stat-card">
            <span class="stat-label">Всего в платформе</span>
            <span class="stat-value">{{ $totals['platformTotal'] }}</span>
        </div>
    </div>

    <nav aria-label="Разделы поддержки" style="display:flex;flex-wrap:wrap;gap:8px;margin-block:0 1.25rem;padding:6px;background:var(--surface-alt);border:1px solid var(--border);border-radius:.85rem;">
        @foreach ($tabs as $tabKey => $tabMeta)
            @php $isActive = $tab === $tabKey; @endphp
            <a
                href="{{ route('support.index', array_filter(['tab' => $tabKey, 'status' => $status !== 'all' ? $status : null, 'q' => $support['query']])) }}"
                @if ($isActive) aria-current="page" @endif
                style="display:inline-flex;align-items:center;gap:8px;padding:.55rem .95rem;border-radius:.65rem;text-decoration:none;font-size:.92rem;font-weight:600;{{ $isActive ? 'background:var(--brand);color:#fff;box-shadow:0 2px 6px rgb(20 88 79 / 18%);' : 'color:var(--text);background:transparent;' }}"
            >
                <span>{{ $tabMeta['label'] }}</span>
                <span style="display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;padding:0 6px;border-radius:999px;font-size:.78rem;font-weight:700;{{ $isActive ? 'background:rgb(255 255 255 / 22%);color:#fff;' : 'background:#e6f0ed;color:var(--brand);' }}">
                    {{ $tabMeta['count'] }}
                </span>
            </a>
        @endforeach
    </nav>

    <section class="section" aria-labelledby="support-filter-heading">
        <h2 id="support-filter-heading" class="visually-hidden">Фильтр обращений</h2>
        <search>
            <form class="filter-bar" method="GET" action="{{ route('support.index') }}">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <div class="filter-group">
                    <label for="support-search">Поиск (ID, имя, @username, текст)</label>
                    <input id="support-search" type="search" name="q" value="{{ $support['query'] }}" placeholder="Например: оплата или @alex">
                </div>
                <div class="filter-group">
                    <label for="support-status">Статус</label>
                    <select id="support-status" name="status">
                        <option value="all" @selected($status === 'all')>Все</option>
                        <option value="open" @selected($status === 'open')>Открытые</option>
                        <option value="closed" @selected($status === 'closed')>Закрытые</option>
                    </select>
                </div>
                @if ($tab === 'stores')
                    <div class="filter-group">
                        <label for="support-store">Бот / проект</label>
                        <select id="support-store" name="store">
                            <option value="">Все боты и проекты</option>
                            @foreach ($support['stores'] as $storeId => $storeLabel)
                                <option value="{{ $storeId }}" @selected($support['storeFilter'] === (string) $storeId)>{{ $storeLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <button type="submit" class="btn-secondary">Применить</button>
                @if ($hasFilter)
                    <a class="btn-outline" href="{{ route('support.index', ['tab' => $tab]) }}">Сбросить</a>
                @endif
            </form>
        </search>
    </section>

    @if ($tab === 'stores')
        <section class="section" aria-labelledby="store-tickets-heading">
            <div class="section-head">
                <div>
                    <h2 id="store-tickets-heading">Обращения клиентов к продавцам ({{ count($support['storeTickets']) }})</h2>
                    <p class="subtext">Нажмите на обращение, чтобы открыть всю переписку и увидеть ответы продавца</p>
                </div>
            </div>

            @if ($support['storeTickets'] === [])
                <div class="empty-state">По текущему фильтру обращения клиентов не найдены.</div>
            @else
                <div style="display:grid;gap:.85rem;">
                    @foreach ($support['storeTickets'] as $ticket)
                        <details style="border:1px solid var(--border);border-radius:.85rem;background:var(--surface);overflow:hidden;">
                            <summary style="padding:1rem 1.15rem;cursor:pointer;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;list-style:none;">
                                <div style="min-width:220px;flex:1;">
                                    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                                        <strong>#{{ $ticket['ticketId'] }} · {{ $ticket['customerName'] }}</strong>
                                        @if ($ticket['customerUsername'])
                                            <span class="ref-code">{{ $ticket['customerUsername'] }}</span>
                                        @endif
                                        <span class="pill-item">{{ $ticket['storeLabel'] }}</span>
                                    </div>
                                    <div class="subtext" style="margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:640px;">
                                        {{ $ticket['lastMessage'] !== '' ? $ticket['lastMessage'] : 'Без текстовых сообщений' }}
                                    </div>
                                </div>
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <span class="badge {{ $ticket['isOpen'] ? 'badge-ok' : 'badge-muted' }}">
                                        {{ $ticket['isOpen'] ? 'Открыто' : 'Закрыто' }}
                                    </span>
                                    <span class="badge badge-info">
                                        {{ $ticket['lastSide'] === 'customer' ? 'Ждёт ответа' : 'Ответил продавец' }}
                                    </span>
                                    <span class="subtext" style="font-size:.82rem;">{{ $ticket['messagesCount'] }} сообщ. · {{ $ticket['updatedAt'] }}</span>
                                </div>
                            </summary>

                            <div style="border-top:1px solid var(--border);padding:1rem 1.15rem;background:var(--surface-alt);display:flex;flex-direction:column;gap:.65rem;">
                                @forelse ($ticket['messages'] as $msg)
                                    @php $isCustomer = $msg['side'] === 'customer'; @endphp
                                    <div style="max-width:82%;align-self:{{ $isCustomer ? 'flex-start' : 'flex-end' }};background:{{ $isCustomer ? '#ffffff' : '#e6f4f0' }};border:1px solid {{ $isCustomer ? 'var(--border)' : '#b7dcd2' }};border-radius:.75rem;padding:.65rem .9rem;">
                                        <div style="display:flex;justify-content:space-between;gap:12px;font-size:.78rem;color:var(--muted);margin-bottom:4px;">
                                            <strong>{{ $isCustomer ? 'Покупатель (ID '.$msg['senderId'].')' : 'Продавец / поддержка (ID '.$msg['senderId'].')' }}</strong>
                                            <span>{{ $msg['sentAt'] }}</span>
                                        </div>
                                        <div style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:.94rem;">
                                            {{ $msg['body'] !== '' ? $msg['body'] : '['.$msg['kind'].']' }}
                                        </div>
                                    </div>
                                @empty
                                    <span class="subtext">Сообщений пока нет.</span>
                                @endforelse
                            </div>
                        </details>
                    @endforeach
                </div>
            @endif
        </section>
    @else
        <section class="section" aria-labelledby="platform-tickets-heading">
            <div class="section-head">
                <div>
                    <h2 id="platform-tickets-heading">Поддержка платформы — ИИ и менеджеры ({{ count($support['platformTickets']) }})</h2>
                    <p class="subtext">Переписка продавцов с ИИ-ассистентом и менеджерами Jogos</p>
                </div>
            </div>

            @if ($support['platformTickets'] === [])
                <div class="empty-state">По текущему фильтру обращения в поддержку платформы не найдены.</div>
            @else
                <div style="display:grid;gap:.85rem;">
                    @foreach ($support['platformTickets'] as $ticket)
                        <details style="border:1px solid var(--border);border-radius:.85rem;background:var(--surface);overflow:hidden;">
                            <summary style="padding:1rem 1.15rem;cursor:pointer;display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;list-style:none;">
                                <div style="min-width:220px;flex:1;">
                                    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
                                        <strong>#{{ $ticket['ticketId'] }} · {{ $ticket['userName'] }}</strong>
                                        @if ($ticket['userUsername'])
                                            <span class="ref-code">{{ $ticket['userUsername'] }}</span>
                                        @endif
                                        <span class="pill-item">{{ $ticket['projectLabel'] }}</span>
                                    </div>
                                    <div class="subtext" style="margin-top:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:640px;">
                                        {{ $ticket['lastMessage'] !== '' ? $ticket['lastMessage'] : 'Без текстовых сообщений' }}
                                    </div>
                                </div>
                                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                    <span class="badge {{ $ticket['isOpen'] ? 'badge-ok' : 'badge-muted' }}">
                                        {{ $ticket['isOpen'] ? 'Открыто' : 'Решено' }}
                                    </span>
                                    <span class="badge badge-muted">{{ $ticket['status'] }}</span>
                                    <span class="subtext" style="font-size:.82rem;">{{ $ticket['messagesCount'] }} сообщ. · {{ $ticket['updatedAt'] }}</span>
                                </div>
                            </summary>

                            <div style="border-top:1px solid var(--border);padding:1rem 1.15rem;background:var(--surface-alt);display:flex;flex-direction:column;gap:.65rem;">
                                @forelse ($ticket['messages'] as $msg)
                                    @php
                                        $isUser = $msg['senderType'] === 'user';
                                        $senderLabel = match ($msg['senderType']) {
                                            'user' => 'Пользователь (ID '.($msg['senderId'] ?? '—').')',
                                            'ai' => 'ИИ-ассистент',
                                            'manager' => 'Менеджер (ID '.($msg['senderId'] ?? '—').')',
                                            default => $msg['senderType'],
                                        };
                                    @endphp
                                    <div style="max-width:82%;align-self:{{ $isUser ? 'flex-start' : 'flex-end' }};background:{{ $isUser ? '#ffffff' : ($msg['senderType'] === 'ai' ? '#eff6ff' : '#e6f4f0') }};border:1px solid {{ $isUser ? 'var(--border)' : ($msg['senderType'] === 'ai' ? '#bfdbfe' : '#b7dcd2') }};border-radius:.75rem;padding:.65rem .9rem;">
                                        <div style="display:flex;justify-content:space-between;gap:12px;font-size:.78rem;color:var(--muted);margin-bottom:4px;">
                                            <strong>{{ $senderLabel }}</strong>
                                            <span>{{ $msg['sentAt'] }}</span>
                                        </div>
                                        <div style="white-space:pre-wrap;overflow-wrap:anywhere;font-size:.94rem;">
                                            {{ $msg['body'] !== '' ? $msg['body'] : '['.$msg['type'].']' }}
                                        </div>
                                    </div>
                                @empty
                                    <span class="subtext">Сообщений пока нет.</span>
                                @endforelse
                            </div>
                        </details>
                    @endforeach
                </div>
            @endif
        </section>
    @endif
@endsection

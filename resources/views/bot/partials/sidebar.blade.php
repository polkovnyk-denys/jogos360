@php
    $active = $section ?? 'settings';
@endphp
<aside class="admin-sidebar" aria-label="Меню панели администратора">
    <div class="sidebar-top">
        <div class="sidebar-brand-group">
            <span class="brand">Jogos</span>
            <span class="sidebar-subtitle">Менеджер платформы</span>
        </div>
        <button
            type="button"
            id="sidebar-toggle"
            class="btn-outline sidebar-toggle"
            aria-expanded="false"
            aria-controls="admin-sidebar-body"
            hidden
        >
            <span aria-hidden="true">☰</span>
            <span>Меню</span>
        </button>
    </div>

    <div id="admin-sidebar-body" class="sidebar-body">
        <nav class="sidebar-nav" aria-label="Разделы кабинета">
            <ul class="sidebar-menu">
                <li>
                    <a
                        class="sidebar-link"
                        href="{{ route('users.index') }}"
                        @if ($active === 'users') aria-current="page" @endif
                    >
                        <span class="sidebar-icon" aria-hidden="true">👥</span>
                        <span>Пользователи</span>
                    </a>
                </li>
                <li>
                    <a
                        class="sidebar-link"
                        href="{{ route('support.index') }}"
                        @if ($active === 'support') aria-current="page" @endif
                    >
                        <span class="sidebar-icon" aria-hidden="true">💬</span>
                        <span>Поддержка</span>
                    </a>
                </li>
                <li>
                    <a
                        class="sidebar-link"
                        href="{{ route('home') }}"
                        @if ($active === 'settings') aria-current="page" @endif
                    >
                        <span class="sidebar-icon" aria-hidden="true">⚙️</span>
                        <span>Настройки</span>
                    </a>
                </li>
                <li>
                    <a class="sidebar-link" href="{{ url('/up') }}">
                        <span class="sidebar-icon" aria-hidden="true">🟢</span>
                        <span>Статус сервера</span>
                    </a>
                </li>
            </ul>
        </nav>

        <div class="sidebar-footer">
            <div class="sidebar-user">
                <span class="sidebar-user-name">{{ $user->name }}</span>
                <span class="sidebar-user-email">{{ $user->email }}</span>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn-outline sidebar-logout">Выйти</button>
            </form>
        </div>
    </div>
</aside>

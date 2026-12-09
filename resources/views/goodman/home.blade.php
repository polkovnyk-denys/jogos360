@extends('goodman.layout')

@section('title', $user ? 'Кабинет · Jogos' : 'Вход · Jogos')

@section('content')
    @if ($user)
        <span class="brand">Jogos</span>
        <h1 id="account-heading">Вы вошли в систему</h1>
        <p class="lead">Активная сессия подтверждена для зарегистрированного аккаунта.</p>

        <dl class="meta">
            <dt>Имя</dt>
            <dd>{{ $user->name }}</dd>
            <dt>E-mail</dt>
            <dd>{{ $user->email }}</dd>
            <dt>Состояние</dt>
            <dd>Авторизован</dd>
        </dl>

        <form method="POST" action="{{ route('logout') }}" aria-labelledby="account-heading">
            @csrf
            <button type="submit" class="primary">Выйти</button>
        </form>

        <div class="links">
            <a href="{{ url('/up') }}">Статус сервера</a>
        </div>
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

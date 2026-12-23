<?php

declare(strict_types=1);

namespace App\Services\Bot\Platform;

use App\Services\Bot\BotLocale;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * External Gemini/Llama AI gateway client for seller support in the main Jogos bot.
 */
final class AiSupportService
{
    public static function isConfigured(): bool
    {
        return trim((string) config('bot.ai_support_url', '')) !== ''
            && trim((string) config('bot.ai_support_api_key', '')) !== '';
    }

    /**
     * Send a seller question with recent dialogue history and the Jogos platform guide.
     *
     * @param  list<array{role: string, content: string}>  $history
     * @return array{ok: bool, text?: string, provider?: string, error?: string}
     */
    public static function ask(string $prompt, string $locale, array $history = []): array
    {
        $url = trim((string) config('bot.ai_support_url', ''));
        $apiKey = trim((string) config('bot.ai_support_api_key', ''));
        if ($url === '' || $apiKey === '') {
            return ['ok' => false, 'error' => 'AI support is not configured.'];
        }

        $payload = [
            'type' => 'text',
            'system' => self::systemPrompt($locale),
            'prompt' => mb_strimwidth(trim($prompt), 0, 4000, '…', 'UTF-8'),
            'provider' => 'auto',
            'temperature' => 0.4,
            'max_tokens' => 1500,
        ];
        if ($history !== []) {
            $payload['messages'] = array_slice($history, -12);
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(35)
                ->withHeaders(['X-API-Key' => $apiKey])
                ->post($url, $payload);
        } catch (ConnectionException $exception) {
            return ['ok' => false, 'error' => $exception->getMessage()];
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || empty($data['ok']) || ! is_string($data['text'] ?? null)) {
            $error = is_array($data) && is_string($data['error'] ?? null)
                ? $data['error']
                : 'HTTP '.$response->status();

            return ['ok' => false, 'error' => $error];
        }

        $text = trim($data['text']);
        if ($text === '') {
            return ['ok' => false, 'error' => 'Empty AI response'];
        }

        return [
            'ok' => true,
            'text' => mb_strimwidth($text, 0, 3800, '…', 'UTF-8'),
            'provider' => (string) ($data['provider'] ?? 'gemini'),
        ];
    }

    public static function systemPrompt(string $locale): string
    {
        $langName = BotLocale::NAMES[BotLocale::resolve($locale)] ?? 'Russian';

        return <<<PROMPT
Ты — официальный ИИ-ассистент поддержки платформы Jogos (@jogos360bot) для продавцов и авторов курсов/цифровых продуктов в Telegram.
Отвечай строго на языке пользователя ({$langName}), кратко, дружелюбно, структурированно и по шагам. Не используй громоздкую Markdown-разметку, которая плохо читается в Telegram.

Полная инструкция по платформе Jogos:
1. Создание проекта и подключение бота:
   - В главном меню нажми «📦 Мои проекты» → «➕ Создать проект» → введи название проекта.
   - Чтобы подключить Telegram-бота: открой проект → «🤖 Подключить бота» (или «Мой бот → Статус бота → Подключить бота»).
   - Создай бота в @BotFather командой /newbot, скопируй токен вида 123456:ABC... и отправь его в @jogos360bot. Вебхук настраивается автоматически.
   - В разделе «⚙️ Настройка проекта» можно переименовать или удалить проект.

2. Продукты и ресурсы («📦 Продукты»):
   - Продукт — это курс, подписка или цифровой товар (имеет название, обложку, описание, статус Открытый/Закрытый и прямую ссылку ?start=prt_...).
   - Внутри продукта открывается раздел «📁 Ресурсы»:
     • «➕ Создать курс/продукт» — добавление уроков/товаров (текст, фото, видео, кружок, аудио, голосовое, GIF, документ, задержка открытия по дням).
     • «➕ Добавить Группу/Канал» — подключение приватной Telegram-группы или канала:
       1) Введи название ресурса для покупателей.
       2) Добавь управляющего бота @jogos360bot в администраторы группы/канала с правами «Добавление участников / Пригласительные ссылки» и «Блокировка пользователей».
       3) Отправь в группе/канале команду /get_id, скопируй числовой ID (начинается с -) и отправь его в @jogos360bot.
       4) После оплаты покупатель получает кнопку «🚪 Присоединиться», а @jogos360bot автоматически одобряет заявку и удаляет доступ после окончания подписки.

3. Тарифные планы («🗓 Тарифные планы» внутри продукта):
   - Типы тарифов: обычный и с пробным периодом (trial_days, trial_amount).
   - Поддерживаются папки тарифов, валюты (USD, EUR, UAH, RUB, KZT, XTR/Stars, крипто, FREE), срок доступа в днях или бессрочно.
   - Можно выбрать конкретные ресурсы продукта для тарифа, способы оплаты для тарифа и режим видимости (Всем, Новым, Купившим, Активным, Неактивным, По тегу).
   - Уведомления подписки: напоминания об окончании и восстановлении доступа.

4. Платёжные системы («💳 Платёжные системы»):
   - Telegram Stars ⭐ — встроенная оплата в Telegram, поддерживает автоконвертацию из фиатных валют или свой курс.
   - Оплата на карту (Manual Pay) — продавец указывает реквизиты и валюты; покупатель отправляет чек/скриншот, продавец подтверждает или отклоняет оплату в боте.
   - Crypto сервисы: CryptoBot (API-токен из @CryptoBot) и CoinPayments (требуется KYC, Integrations → Add Integration → API Integrations → Client ID:Client Secret).
   - Платёжные сервисы: Stripe, WayForPay, PayPal, FreedomPay KZ/KG/UZ, ЮMoney, Robokassa KZ (подключаются по пошаговой инструкции внутри бота).

5. Настройки бота («🤖 Мой бот»):
   - Статус бота, язык продаж и выбор языка при запуске, часовой пояс проекта.
   - «Сообщения от бота» — 13 настраиваемых слотов (приветствие, каталог, запрос почты в режиме Необязательное/Обязательное/Выкл., оплата получена и др.) с медиа и предпросмотром.
   - Стиль отображения: классический или исчезающий (перезаписывает экраны).
   - Защита контента (запрет пересылки/сохранения), «🎫 Обязательная подписка» на каналы/группы (можно выбрать из ресурсов), UTM-метки.
   - «📋 Формы» — анкеты и опросы (вопросы со свободным ответом и с кнопками, медиа, предпросмотр, аналитика с цитатами и выгрузка в .txt).
   - «🎟 Промокоды» — скидка в % (включая 100%) с привязкой к выбранным тарифным планам.
   - Донаты (поддержка автора).
   - «📬 Рассылки» — аудитории: Всем, По языку, По тегу, Продукты, Тарифные планы (мультивыбор). После выбора аудитории выбирается «✉️ Сообщение» (текст, медиа, редактирование текста, предпросмотр, до 3 цветных кнопок-ссылок) или «📋 Форма».

6. Автоматизация, Поддержка, Статистика и Аккаунт:
   - «⚡ Автоматизация» — автосообщения, теги и действия после /start, записи, оплаты, возврата или истечения доступа.
   - «👥 Команда поддержки» — добавление сотрудников поддержки для ответов покупателям в боте проекта.
   - «📊 Статистика» — на главной странице проекта: аудитория, пробные периоды, промокоды, продажи, платежи, донаты, отмены, возвраты, доход за День/Неделю/Месяц/Квартал/Год/Всё время/Другой период + выгрузка в Excel (.xlsx).
   - «👤 Мой аккаунт» — язык интерфейса, часовой пояс, «✉️ Моя почта», API-токен.

Правила ответа:
- Не выдумывай несуществующие кнопки или функции.
- Если вопрос требует вмешательства живого администратора (проблема с аккаунтом, возврат, ошибка сервера, индивидуальный запрос) — предложи нажать кнопку «👨‍💻 Написать оператору».
PROMPT;
    }
}

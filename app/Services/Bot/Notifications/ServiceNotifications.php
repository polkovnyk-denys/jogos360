<?php

declare(strict_types=1);

namespace App\Services\Bot\Notifications;

use App\Services\Bot\Payments\CheckoutService;
use App\Services\Bot\QueueMonitor;
use App\Services\Bot\Telegram\TelegramApi;
use App\Services\Bot\Telegram\TelegramError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ServiceNotifications
{
    public static function enabled(): bool
    {
        return preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', (string) config('bot.service_bot_token')) === 1
            && preg_match('/^-[1-9][0-9]{0,15}$/D', (string) config('bot.service_chat_id')) === 1;
    }

    public static function email(mixed $value): ?string
    {
        $email = is_string($value) ? trim($value) : '';

        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public static function coursePaid(
        int $storeId,
        int $orderId,
        int $courseId,
        string $method,
        ?string $email,
        int $amount,
        string $currency,
        ?string $channel = null,
    ): void {
        $project = $storeId === 0 ? 'основной бот' : (string) $storeId;
        $channel ??= $method === 'stars' ? 'stars' : 'web';
        $methodName = match ($method) {
            'stars' => 'Telegram Stars',
            'promo' => 'Промокод (100%)',
            default => CheckoutService::PROVIDERS[$method],
        };
        $referenceLabel = $method === 'stars' ? 'Платёж ID' : 'Заказ ID';
        $formattedAmount = $currency === 'XTR' ? (string) $amount : CheckoutService::textAmount($amount);
        $email ??= 'не указана';
        $header = $method === 'test' ? '🧪 Тестовый заказ (без оплаты)' : '✅ Оплата курса';
        $amountText = $method === 'test' ? 'без оплаты (тест)' : "{$formattedAmount} {$currency}";

        self::enqueue("payment:{$channel}:{$storeId}:{$orderId}", "{$header}\n"
            ."Проект: {$project}\nКурс ID: {$courseId}\n{$referenceLabel}: {$orderId}\n"
            ."Почта: {$email}\nМетод: {$methodName}\nСумма: {$amountText}");
    }

    public static function sellerRegistered(int $userId, ?int $adminId, ?int $projectId): void
    {
        $message = "👤 Новый продавец\nTelegram ID: {$userId}";
        if ($adminId !== null) {
            $message .= "\nДобавил администратор: {$adminId}";
        }
        if ($projectId !== null) {
            $message .= "\nПроект ID: {$projectId}";
        }

        self::enqueue("seller:{$userId}", $message);
    }

    private static function enqueue(string $key, string $message): void
    {
        if (self::enabled()) {
            DB::table('bot_service_notifications')->insertOrIgnore([
                'event_key' => $key,
                'message' => $message,
                'due_at' => time(),
            ]);
        }
    }

    public function deliverDue(): void
    {
        if (! self::enabled()) {
            return;
        }

        $table = DB::table('bot_service_notifications');
        $messages = (clone $table)->whereNull('sent_at')->where('due_at', '<=', time())
            ->orderBy('due_at')->orderBy('id')->limit(10)->get();
        $bot = new TelegramApi((string) config('bot.service_bot_token'));
        $chat = (int) config('bot.service_chat_id');
        foreach ($messages as $message) {
            try {
                $bot('sendMessage', [
                    'chat_id' => $chat,
                    'text' => $message->message,
                    'protect_content' => true,
                    'link_preview_options' => ['is_disabled' => true],
                ], 5);
            } catch (TelegramError $exception) {
                $attempts = $message->attempts + 1;
                (clone $table)->where('id', $message->id)->update([
                    'attempts' => $attempts,
                    'due_at' => time() + min(3600, 60 * (2 ** min($attempts - 1, 6))),
                ]);
                Log::warning('Не удалось доставить сервисное уведомление.', [
                    'notification_id' => $message->id,
                    'telegram_code' => $exception->getCode(),
                ]);
                QueueMonitor::record('service', 'retry', "Уведомление #{$message->id} ({$message->event_key}): {$exception->getMessage()}", reference: "service:{$message->id}");
                if (in_array($exception->getCode(), [0, 401, 403, 429], true)) {
                    break;
                }

                continue;
            }

            (clone $table)->where('id', $message->id)->update(['sent_at' => time(), 'message' => null]);
            QueueMonitor::record('service', 'sent', "Уведомление #{$message->id} ({$message->event_key}): доставлено", reference: "service:{$message->id}");
        }
    }
}

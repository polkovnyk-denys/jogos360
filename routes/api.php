<?php

use App\Http\Controllers\Bot\CheckoutController;
use App\Http\Controllers\Bot\ProviderWebhookController;
use App\Http\Controllers\Bot\StoreDataController;
use App\Http\Controllers\Bot\TelegramWebhookController;
use App\Http\Middleware\VerifyBotApiToken;
use Illuminate\Support\Facades\Route;

Route::prefix('bot')->group(function (): void {
    Route::post('telegram', TelegramWebhookController::class)->name('bot.telegram');
    Route::match(['GET', 'POST'], 'checkout', CheckoutController::class)->name('bot.checkout');

    Route::prefix('stores/{store}')->whereNumber('store')->middleware(VerifyBotApiToken::class)->group(function (): void {
        Route::get('customers', [StoreDataController::class, 'customers']);
        Route::get('courses', [StoreDataController::class, 'courses']);
        Route::get('orders', [StoreDataController::class, 'orders']);
    });
});

Route::post('webhooks/cryptobot/{store}', [ProviderWebhookController::class, 'cryptobot'])->name('bot.webhooks.cryptobot');
Route::post('webhooks/coinpayments/{store}', [ProviderWebhookController::class, 'coinpayments'])->name('bot.webhooks.coinpayments');
Route::post('webhooks/cryptomus/{store}', [ProviderWebhookController::class, 'cryptomus'])->name('bot.webhooks.cryptomus');
Route::post('webhooks/stripe/{store}', [ProviderWebhookController::class, 'stripe'])->name('bot.webhooks.stripe');
Route::post('webhooks/wayforpay/{store}', [ProviderWebhookController::class, 'wayforpay'])->name('bot.webhooks.wayforpay');
Route::post('webhooks/paypal/{store}', [ProviderWebhookController::class, 'paypal'])->name('bot.webhooks.paypal');
Route::post('webhooks/freedompay_kz/{store}', [ProviderWebhookController::class, 'freedompayKz'])->name('bot.webhooks.freedompay_kz');
Route::post('webhooks/freedompay_kg/{store}', [ProviderWebhookController::class, 'freedompayKg'])->name('bot.webhooks.freedompay_kg');
Route::post('webhooks/freedompay_uz/{store}', [ProviderWebhookController::class, 'freedompayUz'])->name('bot.webhooks.freedompay_uz');
Route::post('webhooks/yoomoney/{store}', [ProviderWebhookController::class, 'yoomoney'])->name('bot.webhooks.yoomoney');
Route::post('webhooks/robokassa_kz/{store}', [ProviderWebhookController::class, 'robokassaKz'])->name('bot.webhooks.robokassa_kz');

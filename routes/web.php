<?php

use App\Http\Controllers\WebAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', [WebAuthController::class, 'home'])->name('home');
Route::get('/login', static fn () => redirect()->route('home'))->name('login');
Route::post('/login', [WebAuthController::class, 'login'])->name('login.attempt');
Route::post('/logout', [WebAuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::get('/users', [WebAuthController::class, 'users'])->middleware('auth')->name('users.index');
Route::get('/users/{telegramId}', [WebAuthController::class, 'showUser'])->whereNumber('telegramId')->middleware('auth')->name('users.show');
Route::post('/users/{telegramId}/gift-plan', [WebAuthController::class, 'giftPlan'])->whereNumber('telegramId')->middleware('auth')->name('users.gift-plan');
Route::post('/users/{telegramId}/message', [WebAuthController::class, 'messageUser'])->whereNumber('telegramId')->middleware('auth')->name('users.message');
Route::post('/users/{telegramId}/projects/{projectId}/toggle-block', [WebAuthController::class, 'toggleProjectBlock'])->whereNumber(['telegramId', 'projectId'])->middleware('auth')->name('users.project.toggle-block');
Route::get('/support', [WebAuthController::class, 'support'])->middleware('auth')->name('support.index');
Route::get('/queues', [WebAuthController::class, 'queues'])->middleware('auth')->name('queues.index');
Route::post('/queues/tick', [WebAuthController::class, 'runTick'])->middleware('auth')->name('queues.tick');
Route::post('/currency-rates/sync', [WebAuthController::class, 'syncCurrencies'])->middleware('auth')->name('currency.sync');

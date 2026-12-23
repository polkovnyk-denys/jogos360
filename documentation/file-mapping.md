# Карта файлов

| Функция | Путь |
| --- | --- |
| Настройки бота и платежей | `config/bot.php`, `.env.example` |
| Маршруты веб-входа и API | `routes/web.php`, `routes/api.php`, совместимый маршрут `/bot.php` в `bootstrap/app.php`, корневой `.htaccess` |
| Веб-авторизация, Telegram webhook, веб-касса и API данных | `WebAuthController`, `app/Http/Controllers/Bot` |
| Создание экземпляров основного и проектных ботов, меню продавцов | `app/Services/Bot/BotApplication.php`, `app/Services/Bot/Platform` (`AuthorAccount.php`, `AiSupportService.php`, `ProjectsManager.php`) |
| Курсы, уроки, локализация, Stars, доступ, кабинет ученика | `app/Services/Bot/Handlers` (`CourseBot.php`, `CourseAdministration.php`, `CustomerCourses.php`, `LearnerAccount.php`), `app/Services/Bot/BotLocale.php`, `lang/*/bot.php`, `lang/*/bot_admin.php` |
| Продукты, тарифные планы, папки, ресурсы, уведомления и витрина | `app/Services/Bot/Handlers` (`ProductAdministration.php`, `ProductTariffs.php`, `ProductNotifications.php`, `ProductStorefront.php`) |
| Запрос почты перед оплатой и выдачей доступа | `app/Services/Bot/Handlers` (`OrderEmail.php`, `BotMessages.php`, `ProductAdministration.php`, `ProductStorefront.php`, `TelegramStars.php`, `WebCheckout.php`), `app/Services/Bot/Payments/OrderEmailMode.php` |
| Раздел «Мой бот» (настройки, сообщения, UTM, формы, промокоды, подарки, донаты) | `ChatBotAdministration.php`, `BotMessages.php`, `BotForms.php`, `PromoAdministration.php`, `GiftsAndDonations.php` в `app/Services/Bot/Handlers` |
| Поддержка, цепочки, рассылки и сообщества | `SupportDesk.php`, `CourseAutomation.php`, `TelegramCommunities.php` в `app/Services/Bot/Handlers` |
| Администрирование проекта, передача и разрешения | `app/Services/Bot/Handlers/ProjectAdministration.php`, `CourseAdministration.php`, `CourseBot.php`, `app/Services/Bot/Platform/ProjectsManager.php`, `ManagesProjects.php`, `bot_project_managers` |
| Клиенты, подписки, автопродление и участники чатов | `ProjectCustomers.php`, `TelegramStars.php`, `TelegramCommunities.php` в `app/Services/Bot/Handlers`, `tests/Feature/ProjectAdministrationTest.php` |
| Шаблон переноса клиентов через поддержку | `resources/templates/import_subscription_template.xlsx` |
| Статистика проекта и выгрузка в Excel | `ProjectStatistics.php` в `app/Services/Bot/Handlers`, `app/Services/Bot/Export/SimpleXlsx.php` |
| Переходы в Telegram и команды /start | `TelegramTraffic.php`, `CourseBot.php`, `WebCheckout.php` в `app/Services/Bot/Handlers`, `app/Http/Controllers/Bot/CheckoutController.php`, `bot_telegram_events` |
| Объявления платформы авторам | `app/Services/Bot/Platform/AnnouncesToAuthors.php` |
| Сервисные уведомления об оплатах, журнал очередей и каталог пользователей | `app/Services/Bot/Notifications/ServiceNotifications.php`, `bot_service_notifications`, `app/Services/Bot/QueueMonitor.php`, `bot_queue_logs`, `app/Services/Bot/AdminUsersDirectory.php` |
| Провайдеры, заказы и проверка платежа | `app/Services/Bot/Payments` (`CheckoutService.php`, `PaymentGateways.php`) |
| Адаптеры платёжных систем | `app/Services/Bot/Payments/Gateways` |
| Хранилище, импорт и миграции | `app/Services/Bot/Persistence` (`StoreDatabase.php`, `LegacyImporter.php`), `database/migrations/*` |
| Модели API чтения | `app/Models/Bot` |
| Представления веб-входа, админ-панели, ошибок и веб-кассы | `resources/views/bot/home.blade.php`, `resources/views/bot/users.blade.php`, `resources/views/bot/partials/sidebar.blade.php`, `resources/views/bot/layout.blade.php`, `resources/views/errors/{403,404}.blade.php`, `resources/views/bot/checkout.blade.php` |
| Команды и планировщик | `app/Console/Commands/Bot*.php`, `routes/console.php` |
| Тесты приложения | `tests/Feature/BotTest.php`, `tests/Feature/WebAuthTest.php` |

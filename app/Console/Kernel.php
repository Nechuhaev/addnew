<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Тимчасові локальні фото нових оголошень (після публікації вони вже в S3).
        // Раніше чистка шукала storage/app/ads замість storage/app/public/ads і нічого не видаляла.
        // Ліміт інодів хостингу: копії фото (public/thumbs) і прострочені файлові сесії — щодня
    $schedule->command('thumbs:prune --apply --days=120')->dailyAt('04:10')->withoutOverlapping()->appendOutputTo(storage_path('logs/thumbs-prune.log'));
    // Попередження продавцям про шахраїв у Viber (29.12.2026): щогодини по 100 листів, доки не надіслано всім
    $schedule->command('notices:send scam-warning --apply --limit=100')->hourlyAt(25)->withoutOverlapping()->appendOutputTo(storage_path('logs/notices.log'));
    $schedule->command('ads:clean-temp-images --days=7')
            ->mondays()->at('17:00')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/ads-clean-temp-images.log'));

        // Щонеділі — обрізає логи cron-задач понад 5 МБ до останнього 1 МБ
        $schedule->command('logs:trim --max=5 --keep=1')
            ->weeklyOn(0, '04:20')
            ->withoutOverlapping();

        $schedule->command('sitemap:rebuild')->fridays()->at('17:00')->runInBackground();
        // Фід товарів для Google Merchant Center (public/merchant-feed.xml) — щодня після оновлення цін
        $schedule->command('merchant:feed')->dailyAt('05:20')->withoutOverlapping()->runInBackground()->appendOutputTo(storage_path('logs/merchant-feed.log'));

        // Позначка чутливих оголошень (ads.is_sensitive) — для фільтра списків
        $schedule->command('ads:mark-sensitive')
            ->hourly()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/mark-sensitive.log'));

        // IndexNow: нові й зняті з публікації оголошення → Bing (і пошук ChatGPT/Copilot). Потрібен INDEXNOW_KEY у .env
        $schedule->command('seo:indexnow')
            ->everyFifteenMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/indexnow.log'));

        // Щодня о 04:40 — статистика цін для сторінок /ceny
        $schedule->command('prices:warm')
            ->dailyAt('04:40')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/prices-warm.log'));
    // Раз на тиждень (понеділок, 05:00) — поповнює семантику й контент-план,
    // якщо запланованих тем лишилось мало (MIN_PLANNED_ARTICLES).
    $schedule->command('content:build-plan')
        ->weeklyOn(1, '05:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/content-build-plan.log'));

    // Щодня о 09:00 — публікує 1 статтю (або POSTS_PER_RUN, якщо змінили в .env)
    $schedule->command('content:publish')
        ->dailyAt('09:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/content-publish.log'));

    // Раз на тиждень (четвер, 06:00) — оновлює старі малопереглядові статті.
    $schedule->command('content:refresh')
        ->weeklyOn(4, '06:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/content-refresh.log'));

    // Раз на день — перевіряє статус індексації статей у Google Search Console.
    $schedule->command('content:check-index')
        ->dailyAt('10:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/content-check-index.log'));

    // Раз на день — статус індексації оголошень, категорій і тегів (стовпчик «Индекс» в адмінці).
    // Ліміт URL Inspection — 2000/добу на властивість: 50 бере content:check-index, решту — цей (SEO_INDEX_CHECK_PER_DAY).
    $schedule->command('seo:index-status')
        ->dailyAt('11:10')
        ->withoutOverlapping(180)
        ->appendOutputTo(storage_path('logs/seo-index-status.log'));

    // Щодня о 12:20 — відправка на індексацію (IndexNow усе відкрите й ще не надіслане; Google Indexing API —
    // до GOOGLE_INDEXING_PER_DAY сторінок, яких немає в індексі). Після seo:index-status (11:10).
    $schedule->command('seo:submit-index')
        ->dailyAt('12:20')
        ->withoutOverlapping(120)
        ->appendOutputTo(storage_path('logs/seo-submit-index.log'));

    // Щодня о 07:40 — статистика Bing Webmaster Tools (потрібен BING_WEBMASTER_API_KEY)
    $schedule->command('seo:bing-stats')
        ->dailyAt('07:40')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/seo-bing-stats.log'));

    // Safety-net: sitemap і так перегенеровується автоматично всередині
    // content:publish/content:refresh, цей запис — просто підстраховка.
    $schedule->command('content:sitemap')
        ->dailyAt('08:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/content-sitemap.log'));

    // Щонеділі прибирає осиротілі звʼязки ad_tag (лишаються після видалення товарів/магазинів).
    $schedule->command('adtags:cleanup-orphans --apply')
        ->weeklyOn(0, '03:30')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/adtags-cleanup.log'));
    $schedule->command('ads:moderate --apply --no-block')->weeklyOn(1, '04:00')->withoutOverlapping()->appendOutputTo(storage_path('logs/moderation.log'));
    // Щомісяця: noindex для оголошень, яким виповнилося 3 роки без показів у Google, і зняття позначки
    // з тих, що отримали покази (ads:stale-audit). Sitemap підхопить зміни в найближчу п'ятницю.
    $schedule->command('ads:stale-audit --apply')->monthlyOn(3, '04:40')->withoutOverlapping()->appendOutputTo(storage_path('logs/stale-ads.log'));
        
        // Щогодини — перевіряє ціну/наявність товарів у джерелах (competitor_url/url).
    // Ліміт підвищений порівняно з дефолтом, бо товарів багато тисяч —
    // інакше повний цикл перевірки займе непристойно довго.
    $schedule->command('products:monitor-prices --limit=150')
        ->hourly()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/products-monitor-prices.log'));

    // products:seo-optimize (AI-переписування карток товарів) вимкнено: синхронізація фіду
    // щоразу перезаписує назву й опис даними магазину, тож результат AI зникав. Команда лишається
    // для ручного запуску.
        
        // Щогодини — перевіряє доступність зображень оголошень, замінює
    // биті (403/404 на S3) на локальний placeholder. mod_pagespeed
    // сам підміняє <img> ще до браузера, тому фікс має бути в БД.
    $schedule->command('ads:check-images --limit=100')
        ->hourly()
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/ads-check-images.log'));
        
        // Щосереди — чистка назв приватних оголошень кодом (телефони, посилання, емодзі,
    // ВЕЛИКІ ЛІТЕРИ) замість AI-переписування ads:seo-optimize (лишається для ручного запуску).
    $schedule->command('ads:clean-titles --apply')
        ->weeklyOn(3, '12:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/ads-clean-titles.log'));

    // Раз на місяць — старі зменшені копії фото (public/thumbs); потрібні створяться знову при показі
    $schedule->command('thumbs:clean --days=90')
        ->monthlyOn(2, '03:20')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/thumbs-clean.log'));

            // Раз на день — звіряє email магазинів з тим, що реально вказано
    // на їхніх сайтах, автоматично оновлює при розбіжності.
    $schedule->command('shops:check-email --limit=50')
        ->weeklyOn(5, '13:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/shops-check-email.log'));

            // tags:seo-optimize (AI-тексти тегів) вимкнено: сторінка тегу без власного тексту
    // показує фактичний вступ із даних (App\Services\Seo\TagSeoText). Команда лишається для ручного запуску.

            // Щоночі о 00:10 — рахує оголошення/нових користувачів/нові
    // магазини за ВЧОРАШНІЙ день і зберігає в адмінський звіт.
    // Щодня о 10:47 — листи про зниження ціни на товари з обраного (≥3%).
    $schedule->command('favorites:notify-price-drops')
        ->dailyAt('10:47')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/favorites-price-drops.log'));

    // Щонеділі — прибирає журнал пошукових запитів, старший за 12 місяців.
    $schedule->command('search:prune')
        ->weeklyOn(0, '03:47')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/search-prune.log'));

    // Кожні 5 хв — оновлює фіди магазинів, яким настав час (частота — у налаштуваннях фіда).
    $schedule->command('feeds:sync')
        ->everyFiveMinutes()
        ->withoutOverlapping(180)
        ->appendOutputTo(storage_path('logs/feeds-sync.log'));

    $schedule->command('report:daily')
        ->dailyAt('00:10')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/report-daily.log'));

    // AI-дзвінки магазинам (/admin/caller). Робочий час, ліміти й вимикачі —
    // у налаштуваннях модуля в адмінці; поза робочим часом команда нічого не робить.
    // Щохвилини: аналіз завершених розмов + автонабір.
    $schedule->command('caller:run')
        ->everyMinute()
        ->withoutOverlapping(10)
        ->appendOutputTo(storage_path('logs/caller.log'));

    // Кожні 5 хв — листи з інструкцією тим, хто погодився.
    $schedule->command('caller:send-emails')
        ->everyFiveMinutes()
        ->withoutOverlapping(10)
        ->appendOutputTo(storage_path('logs/caller-emails.log'));

    // Раз на день — хто з тих, кому дзвонили, зареєструвався на сайті.
    $schedule->command('caller:track-conversions')
        ->dailyAt('07:00')
        ->withoutOverlapping()
        ->appendOutputTo(storage_path('logs/caller.log'));

    }
    

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}

<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class CronRunnerController extends Controller
{
    /** Скільки пропущених хвилин наздоганяти за один виклик */
    const MAX_CATCHUP_MINUTES = 60;
    const LAST_MINUTE_KEY = 'cron_runner_last_minute';

    /**
     * Зовнішній тригер Laravel Scheduler — обхід зламаного системного
     * cron (CloudLinux CageFS) на хостингу. Викликається зовнішнім сервісом
     * (GitHub Actions кожні 5 хв, cron-job.org тощо) замість системного crontab.
     * Захищено секретним токеном з .env — без нього 403.
     *
     * Зовнішні виклики приходять із затримками й не щохвилини, а schedule:run
     * запускає лише задачі, призначені на поточну хвилину. Тому тут виконуються
     * всі задачі, що мали спрацювати з попереднього виклику (до MAX_CATCHUP_MINUTES),
     * кожна — один раз.
     */
    public function run($token)
    {
        $expected = env('CRON_SECRET_TOKEN');

        if (empty($expected) || !hash_equals($expected, (string) $token)) {
            abort(403);
        }

        // Примусово фіксуємо таймзону: web і CLI на shared-хостингу можуть мати різний date.timezone.
        date_default_timezone_set(config('app.timezone'));
        @set_time_limit(280);
        ignore_user_abort(true);

        app(ConsoleKernel::class); // реєструє розклад (App\Console\Kernel::schedule)
        $schedule = app(Schedule::class);

        $now = Carbon::now()->startOfMinute();
        $last = Cache::get(self::LAST_MINUTE_KEY);
        $from = $last ? Carbon::parse($last)->addMinute() : $now->copy();
        if ($from->lt($now->copy()->subMinutes(self::MAX_CATCHUP_MINUTES - 1))) {
            $from = $now->copy()->subMinutes(self::MAX_CATCHUP_MINUTES - 1);
        }
        if ($from->gt($now)) {
            return $this->respond('Цю хвилину вже оброблено', []);
        }
        Cache::forever(self::LAST_MINUTE_KEY, $now->toDateTimeString());

        // Які задачі мали спрацювати в будь-яку з пропущених хвилин (кожна один раз)
        $due = [];
        for ($minute = $from->copy(); $minute->lte($now); $minute->addMinute()) {
            Carbon::setTestNow($minute->copy());
            foreach ($schedule->dueEvents(app()) as $event) {
                $due[$event->mutexName()] = $event;
            }
        }
        Carbon::setTestNow();

        // Відповідаємо одразу, а задачі виконуємо вже після відправки відповіді (terminating):
        // інакше зовнішній тригер (cron-job.org, ліміт ~30 с) чекає на довгі задачі, падає з тайм-аутом
        // і з часом сам вимикає задачу. ignore_user_abort(true) вище — робота не обривається, коли клієнт відключився.
        $events = array_values($due);
        app()->terminating(function () use ($events) {
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();   // lsphp: закрити з'єднання з клієнтом перед роботою
            }
            foreach ($events as $event) {
                if (!$event->filtersPass(app())) {
                    continue;
                }
                // Хостинг рахує процесорні хвилини (ліміт 100/добу): пишемо, скільки процесора й часу з'їла кожна задача
                $cpu0 = self::cpuSeconds();
                $t0 = microtime(true);
                try {
                    $event->run(app());
                } catch (\Throwable $e) {
                    report($e);
                }
                self::logTiming($event->getSummaryForDisplay(), self::cpuSeconds() - $cpu0, microtime(true) - $t0);
            }
        });

        $names = array_map(function ($event) {
            return $event->getSummaryForDisplay();
        }, $events);

        return $this->respond('Хвилини ' . $from->format('H:i') . '–' . $now->format('H:i') . ' (задачі виконуються після відповіді)', $names);
    }

    /** Процесорний час цього процесу й дочірніх (команди без runInBackground виконуються як дочірні процеси) */
    protected static function cpuSeconds(): float
    {
        $self = getrusage(0);
        $children = getrusage(1);
        $sum = 0.0;
        foreach ([$self, $children] as $u) {
            $sum += ($u['ru_utime.tv_sec'] ?? 0) + ($u['ru_utime.tv_usec'] ?? 0) / 1e6
                + ($u['ru_stime.tv_sec'] ?? 0) + ($u['ru_stime.tv_usec'] ?? 0) / 1e6;
        }

        return $sum;
    }

    /** storage/logs/cron-timing.log: «час  процесор_с  тривалість_с  задача» — один рядок на задачу */
    protected static function logTiming(string $task, float $cpu, float $wall): void
    {
        $line = sprintf("%s\t%.2f\t%.1f\t%s\n", date('Y-m-d H:i:s'), $cpu, $wall, mb_substr($task, 0, 150));
        @file_put_contents(storage_path('logs/cron-timing.log'), $line, FILE_APPEND | LOCK_EX);
    }

    protected function respond(string $window, array $ran)
    {
        $debug = 'PHP timezone: ' . date_default_timezone_get()
            . ' | Laravel now(): ' . now()->toDateTimeString();
        $body = "OK\n{$debug}\n{$window}; запущено задач: " . count($ran) . "\n" . implode("\n", $ran) . "\n";

        // Content-Length і Connection: close — щоб клієнт закрив з'єднання, не чекаючи кінця фонової роботи
        return response($body)->header('Content-Type', 'text/plain')
            ->header('Content-Length', (string) strlen($body))
            ->header('Connection', 'close');
    }
}

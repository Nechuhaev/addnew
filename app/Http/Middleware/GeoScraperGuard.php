<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Захист сторінок «місто × категорія» (/r/..., /ru/r/...) від розподіленого скрейпера.
 *
 * 15–16.12.2026 скрейпер із ~57 тис. IP (мережа проксі) робив до 300 запитів на хвилину до /r/...,
 * з браузерними User-Agent і підробленим referer https://addnew.biz/ або без нього, і вичерпував
 * ліміт процесорних хвилин хостингу (508). За IP його не заблокувати, тому фільтр за поведінкою:
 * «холодний» запит — без cookie сесії сайту, з referer нашого сайту або без referer, не від пошукового бота.
 * Людина, що ходить сайтом, має cookie; людина з Google — referer google. Таких «холодних» запитів
 * пропускаємо не більше LIMIT_PER_MINUTE на хвилину на весь сайт, решта отримує легку 429 ще до старту
 * сесії й роутингу. Лічильник — один файл зі flock (без нових інодів і без запитів до БД).
 */
class GeoScraperGuard
{
    const LIMIT_PER_MINUTE = 30;

    /** Пошукові й AI-пошукові боти — не обмежуємо (вони мають власний темп обходу) */
    const BOTS = '~(googlebot|google-inspectiontool|googleother|adsbot-google|storebot-google|mediapartners-google|bingbot|bingpreview|duckduckbot|applebot|oai-searchbot|chatgpt-user|gptbot|perplexitybot|claudebot|claude-searchbot)~i';

    public function handle($request, Closure $next)
    {
        if (!$this->isGeoPage($request) || !$this->isCold($request)) {
            return $next($request);
        }
        if ($this->hit() > self::LIMIT_PER_MINUTE) {
            return response('Too many requests', 429, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Retry-After' => '60',
                'X-Robots-Tag' => 'noindex',
                'Cache-Control' => 'no-store',
            ]);
        }

        return $next($request);
    }

    protected function isGeoPage($request): bool
    {
        return $request->isMethod('GET') && preg_match('~^(ru/)?r/~', ltrim($request->path(), '/'));
    }

    protected function isCold($request): bool
    {
        if ($request->cookies->has(config('session.cookie'))) {
            return false;
        }
        if (preg_match(self::BOTS, (string) $request->userAgent())) {
            return false;
        }
        $referer = (string) $request->headers->get('referer', '');
        $host = parse_url($referer, PHP_URL_HOST);

        return $referer === '' || $host === $request->getHost() || $host === 'www.' . $request->getHost();
    }

    /** Кількість «холодних» запитів у поточній хвилині (разом із цим) */
    protected function hit(): int
    {
        $fp = @fopen(storage_path('framework/geo-guard.counter'), 'c+');
        if (!$fp) {
            return 0;   // не змогли відкрити лічильник — не блокуємо людей
        }
        try {
            flock($fp, LOCK_EX);
            $minute = (int) floor(time() / 60);
            [$m, $n] = array_map('intval', explode(':', (string) stream_get_contents($fp)) + [0, 0]);
            $n = $m === $minute ? $n + 1 : 1;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, $minute . ':' . $n);
            fflush($fp);

            return $n;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}

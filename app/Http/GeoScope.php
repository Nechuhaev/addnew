<?php

namespace App\Http;

use App\AdCity;
use App\AdCountry;
use App\AdRegion;

/**
 * Гео-сторінки сайту — лише для України. Країни, регіони й міста інших країн (Росія, США, Німеччина…)
 * не мають своїх сторінок (/regions/..., /r/{місто}/{категорія}): їх масово обходив скрейпер
 * (15–17.12.2026) і вичерпував ліміт процесорних хвилин хостингу, а пошукового трафіку вони не давали.
 * Для таких адрес — легка 404 без шаблону сайту.
 */
class GeoScope
{
    const UKRAINE_ID = 62;   // ad_countries.id (див. RebuildSitemap::COUNTRY_ID)

    /** id країни для країни / регіону / міста; null — невідомо */
    public static function countryId($entity): ?int
    {
        if ($entity instanceof AdCountry) {
            return (int) $entity->id;
        }
        if ($entity instanceof AdRegion) {
            return (int) $entity->country_id;
        }
        if ($entity instanceof AdCity) {
            return $entity->region ? (int) $entity->region->country_id : null;
        }

        return null;
    }

    public static function isUkraine($entity): bool
    {
        return self::countryId($entity) === self::UKRAINE_ID;
    }

    /**
     * Слаг фільтра /r/{slug}/... належить Україні? Слаги міст повторюються в різних країнах
     * («odessa» — і Одеса, і місто в Техасі), тому true, якщо в Україні є хоч одна країна/регіон/місто з таким слагом.
     */
    public static function isUkrainianSlug(string $slug): bool
    {
        return AdCountry::where('id', self::UKRAINE_ID)->where('slug', $slug)->exists()
            || AdRegion::where('country_id', self::UKRAINE_ID)->where('slug', $slug)->exists()
            || AdCity::where('ad_cities.slug', $slug)
                ->join('ad_regions', 'ad_regions.id', '=', 'ad_cities.region_id')
                ->where('ad_regions.country_id', self::UKRAINE_ID)->exists();
    }

    /** Легка 404: кілька рядків HTML і посилання на головну, noindex, кеш на добу */
    public static function notFound(string $uk = 'Сторінку не знайдено.', string $ru = 'Страница не найдена.')
    {
        $isRu = app()->getLocale() === 'ru';
        $home = $isRu ? url('/ru') : url('/');
        $html = '<!doctype html><html lang="' . ($isRu ? 'ru' : 'uk') . '"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta name="viewport" content="width=device-width"><title>Addnew.biz</title></head><body style="font-family:sans-serif;padding:24px">'
            . '<p>' . e($isRu ? $ru : $uk) . '</p><p><a href="' . e($home) . '">' . e($isRu ? 'На главную' : 'На головну') . '</a></p></body></html>';

        return response($html, 404, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}

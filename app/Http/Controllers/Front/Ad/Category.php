<?php

namespace App\Http\Controllers\Front\Ad;

use App\Ad;
use App\AdCategory;
use App\AdCity;
use App\AdCountry;
use App\AdRegion;
use App\AdTag;
use App\Http\Controllers\Controller;
use App\SeoField;
use App\Services\ListingFilters;
use Doctrine\DBAL\Query\QueryBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

class Category extends Controller
{
    // Розділ з меншою кількістю оголошень — noindex (тонка сторінка), доки не наповниться
    const MIN_INDEX_ADS = 3;

    private $filter = null;

    private $category_id = [];

    private $included_categories = [];

    // Чутлива категорія (SeoRules): у ній власні оголошення показуються, в інших — ні
    private $sensitive = false;

    public function page($category, $subcategory = null) {
        return $this->getList($category, $subcategory, null);
    }

    public function filter($filter, $category, $subcategory = null) {
        return $this->getList($category, $subcategory, $filter);
    }

    private function getList($category, $subcategory, $filter = null) {

        $this->filter = $filter;

        $categorySlug = $subcategory ?? $category;

        $entity = AdCategory::where('slug', $categorySlug)->first();

        if (!$entity) abort(404);
        $this->sensitive = \App\Services\SeoRules::isSensitiveCategory($entity);

        // фикс ошибки с ad-category/slug
        if (!$entity->parent_id && $subcategory) return  redirect(route('category.page', [
            'category' => $subcategory
        ]));

        $this->category_id = $entity->id;



        $this->included_categories[] = $entity->id;
        if ($entity->children()) {
            foreach ($entity->children()->pluck('id') as $category_in) {
                $this->included_categories[] = $category_in;
            }
        }


        $listingFilters = ListingFilters::fromRequest(request());
        $results = $listingFilters->apply($this->getFilteredResultsQuery())
            ->paginate(15)
            ->appends($listingFilters->query());

        // Місто/регіон без жодного оголошення в розділі — порожня сторінка без цінності для людей і пошуку.
        // 16.12.2026 розподілений скрейпер (57 тис. IP) обходив тисячі комбінацій «місто × категорія» (переважно
        // закордонні міста без оголошень) і вичерпав ліміт процесора хостингу (508). Тому віддаємо легку 404
        // без рендеру шаблону, FAQ, фільтрів і тегів.
        if ($this->filter && $results->total() === 0 && !$listingFilters->isActive()) {
            return self::emptyGeoResponse();
        }

        // SEO fields
        $seo_field = SeoField::where('index', 'ad-category')->first();

        if ($this->filter) {
//            $filter_entity = AdCountry::whereSlug($this->filter)->first() ?? AdRegion::whereSlug($this->filter)->first() ?? AdCity::whereSlug($this->filter)->first();
            $filter_entity = AdRegion::whereSlug($this->filter)->first() ?? AdCity::whereSlug($this->filter)->first();

            if (!$filter_entity) {
                return redirect('/', 301);
            }
        }

        // ---in_place---: «в Україні» / «у місті Київ» / «у регіоні Київська обл» (граматично коректно в реченні)
        $isRuLocale = app()->getLocale() === 'ru';
        if (empty($filter_entity)) {
            $inPlace = $isRuLocale ? 'в Украине' : 'в Україні';
        } elseif ($filter_entity instanceof AdCity) {
            $inPlace = ($isRuLocale ? 'в городе ' : 'у місті ') . $filter_entity->name;
        } else {
            $inPlace = ($isRuLocale ? 'в регионе ' : 'у регіоні ') . $filter_entity->name;
        }

        if ($seo_field) {
            $parent = $entity->parent;
            $entity_values = [
                '---category_name---'  => $entity->name,
                '---parent_name---'    => ($parent) ? $entity->parent->name : '',
                '---filtered_name---'  => $filter_entity->name ?? (app()->getLocale() === 'ru' ? 'Украине' : 'Україні'),
                '---full_filtered_name---'    => $filter_entity->address_format ?? (app()->getLocale() === 'ru' ? 'Украине' : 'Україні'),
                '---in_place---' => $inPlace,
            ];
            // Власні поля категорії, якщо порожні — загальний шаблон (з урахуванням мови)
            $meta = \App\Services\LocalizedMeta::build($entity, $seo_field, $entity_values);
        } else {
            $entity_values = [
                '---filtered_name---'  => $filter_entity->name ?? (app()->getLocale() === 'ru' ? 'Украине' : 'Україні'),
                '---full_filtered_name---'    => $filter_entity->address_format ?? (app()->getLocale() === 'ru' ? 'Украине' : 'Україні'),
                '---in_place---' => $inPlace,
            ];

            $meta = [
                'meta_title' => strtr((string) $entity->meta_title, $entity_values),
                'meta_description' => strtr((string) $entity->meta_description, $entity_values),
                'description' => strtr((string) $entity->content, $entity_values),
            ];
        }


        if (request()->get('page')) {
            $meta['description'] = false;
        }

        $microdata_info = $this->getMicrodata();

        $ads = Ad::getLoopArray($results);

        // Гео-сторінки країн із config('seo.noindex_countries') — noindex, follow
        $filterCountry = null;
        if (!empty($filter_entity)) {
            $filterCountry = $filter_entity instanceof AdCity
                ? optional(optional($filter_entity->region)->country)->slug
                : optional($filter_entity->country)->slug;
        }

        $isRu = app()->getLocale() === 'ru';
        $h1 = !empty($filter_entity)
            ? $entity->name . ' — ' . $filter_entity->name
            : $entity->name . ($isRu ? ' в Украине' : ' в Україні');

        $filters = $this->getFilters();
        $faq = (!request()->get('page') && !$listingFilters->isActive())
            ? \App\Services\GeoFaq::forCategory($entity, $filter_entity ?? null, $results->total(), $filters, $this->included_categories)
            : [];

        // Ручні FAQ з тексту розділу — першими в спільному блоці «Часті запитання» (один FAQPage)
        if (!empty($meta['description'])) {
            [$textFaq, $meta['description']] = \App\Services\GeoFaq::extractFromHtml((string) $meta['description']);
            if ($textFaq && !request()->get('page') && !$listingFilters->isActive()) {
                $faq = array_merge($textFaq, $faq);
            }
        }

        // Чутлива категорія (напр. «Знайомства і контакти») — noindex + без AdSense
        $sensitive = \App\Services\SeoRules::isSensitiveCategory($entity);
        if ($sensitive) {
            \App\Http\AdSense::disable();
            $faq = [];
        }

        // Посилання на сторінку цін розділу (/ceny/{slug}), якщо статистика є
        $pricesLink = null;
        if (!$sensitive && !request()->get('page')) {
            $priceStats = \App\Services\PriceStats::forCategory($entity);
            if ($priceStats) {
                $pricesLink = ['url' => \App\Http\Controllers\Front\Ad\Prices::url($entity), 'median' => $priceStats['median']];
            }
        }

        // «Розділ у цифрах» — дані розділу по Україні (лише без фільтра міста, 1-ша сторінка)
        $dataText = '';
        if (!$sensitive && empty($filter_entity) && !request()->get('page') && !$listingFilters->isActive()) {
            $dataText = (new \App\Services\Seo\CategoryDataText())->build($entity, $this->included_categories);
        }

        // Менше MIN_INDEX_ADS оголошень — тонка сторінка: noindex, доки розділ не наповниться
        $thin = $results->total() < self::MIN_INDEX_ADS;

        return view('front.ad.category')->with([
            'dataText' => $dataText,
            'pricesLink' => $pricesLink,
            'faq' => $faq,
            'h1' => $h1,
            'noindex' => $sensitive || $thin || \App\Services\SeoRules::isNoindexCountry($filterCountry),
            'entity' => $entity,
            'filters' => $filters,
            'listingFilters' => $listingFilters,
            'total' => $results->total(),
            'filter' => $this->filter,
            'ads' => $ads,
            'links' => $results->onEachSide(1)->links('front.widgets.paginate'),
            'tags' => AdTag::getAdsTags($ads),
            'breadcrumbs' => (!$this->filter) ? 'category.page' : 'filtered.category.page',
            'microdata' => $microdata_info,
            'meta' => $meta
        ]);
    }


    private function getMicrodata() {
        $query = DB::table('ad_categories')
            ->selectRaw('min(ads.price) as min, max(ads.price) as max, count(ads.id) as ads_count')
            ->leftJoin('ads', 'ad_categories.id', '=', 'ads.category_id')
            ->leftJoin('ad_cities', 'ad_cities.id', '=', 'ads.city_id')
            ->leftJoin('ad_regions', 'ad_regions.id', '=', 'ad_cities.region_id')
            ->leftJoin('ad_countries', 'ad_countries.id', '=', 'ad_regions.country_id')
            ->whereIn('ad_categories.id', $this->included_categories)
            ->where('ads.price', '>', 0)
            ->when(!$this->sensitive, function ($q) {
                $q->where('ads.is_sensitive', 0);
            });

        if ($this->filter) {
            $entity = AdCountry::whereSlug($this->filter)->first();
            $condition = 'country_id';
            if (!$entity) {
                $entity = AdRegion::whereSlug($this->filter)->first();
                $condition = 'region_id';
                if (!$entity) {
                    $entity = AdCity::whereSlug($this->filter)->first();
                    $condition = 'city_id';
                }
            }

            $query->where($condition, $entity->id);
        }

        return $query->first();
    }

    /** Легка 404 для порожньої гео-сторінки розділу: без шаблону сайту, з посиланням на головну */
    private static function emptyGeoResponse()
    {
        $ru = app()->getLocale() === 'ru';
        $home = $ru ? url('/ru') : url('/');
        $text = $ru ? 'В этом городе пока нет объявлений в этом разделе.' : 'У цьому місті поки немає оголошень у цьому розділі.';
        $link = $ru ? 'На главную' : 'На головну';
        $html = '<!doctype html><html lang="' . ($ru ? 'ru' : 'uk') . '"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta name="viewport" content="width=device-width"><title>Addnew.biz</title></head><body style="font-family:sans-serif;padding:24px">'
            . '<p>' . e($text) . '</p><p><a href="' . e($home) . '">' . e($link) . '</a></p></body></html>';

        return response($html, 404, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    private function getFilteredResultsQuery() : Builder {
        if ($this->filter) {
            $entity = AdCountry::whereSlug($this->filter)->first();
            $condition = 'country_id';
            if (!$entity) {
                $entity = AdRegion::whereSlug($this->filter)->first();
                $condition = 'region_id';
                if (!$entity) {
                    $entity = AdCity::whereSlug($this->filter)->first();
                    $condition = 'city_id';
                }
            }
        }
        $results = Ad::getAds()->whereIn('ad_categories.id', $this->included_categories);
        if (!$this->sensitive) {
            Ad::withoutSensitive($results);
        }
                
        // Обмеження "тільки Україна" прибрано — категорії тепер показують товари з будь-якої країни.
        if ($this->filter) {
            if (!$entity) abort(404);
            $results->where($condition, $entity->id);
        }

        return $results;
    }

    /**
     * Вернуть набор фильтров, который будет актуальным для текущей страницы
     * @return array
     */
    private function getFilters() {

        $filters = null;
        if ($this->filter) {

            // Фильтр по городам
            $entity = AdRegion::whereSlug($this->filter)->first();

            if ($entity) {
                $results = Ad::getAds()
                    ->selectRaw('COUNT(ads.id) as ads_count')
                    ->where('ads.is_sensitive', $this->sensitive ? 1 : 0)
                    ->whereIn('ad_categories.id', $this->included_categories)
                    ->where('region_id', $entity->id)
                    ->groupBy('city_id')
                    ->get()->toArray();

                $ids = array_column($results, 'city_id');
                $ads_counts = array_column($results, 'ads_count', 'city_id');

                $filters = AdCity::find($ids);
            }

        } else {

            // Фильтр по областям
            $entity = AdCountry::getCurrentCountry();


            $results = Ad::getAds()
                ->selectRaw('COUNT(ads.id) as ads_count')
                ->where('ads.is_sensitive', $this->sensitive ? 1 : 0)
                ->whereIn('ad_categories.id', $this->included_categories)
                ->where('country_id', $entity->id)
                ->groupBy('region_id')
                ->get()->toArray();

            $ids = array_column($results, 'region_id');
            $ads_counts = array_column($results, 'ads_count', 'region_id');
            $filters = AdRegion::find($ids);

        }


        if ($filters) {
            $data = [];
            $category = AdCategory::find($this->category_id);
            foreach ($filters as $filter) {

                if ($category->parent_id) {
                    $url = route('filtered_subcategory.page', [
                        'filter' => $filter->slug,
                        'category' => $category->parent->slug,
                        'subcategory' => $category->slug
                    ]);
                } else {
                    $url = route('filtered_category.page', [
                        'filter' => $filter->slug,
                        'category' => $category->slug,
                    ]);
                }



                $data[] = [
                    'name' => $filter->name,
                    'ads_count' => $ads_counts[$filter->id],
                    'url' => $url,
                    'image' => $filter->image ?? null,
                ];
            }

            usort($data, function ($a, $b) {
                return $b['ads_count'] <=> $a['ads_count'];
            });

            return $data;
        } else {
            return null;
        }

    }
}

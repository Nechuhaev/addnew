@extends('front.layout')

@section('meta_title', $meta['meta_title'] ?? $ad->name)

@section('meta_description', $meta['meta_description'] ?? $ad->content)

@section('style')
    @php $imgHost = parse_url((string) $ad->image, PHP_URL_HOST); @endphp
    @if($imgHost && $imgHost !== request()->getHost())
        {{-- Головне фото (LCP) лежить на іншому домені (S3) — з'єднання відкриваємо заздалегідь --}}
        <link rel="preconnect" href="https://{{ $imgHost }}">
    @endif
@endsection

@section('load-scripts')
    {{-- Google Maps (~240 KB) вантажиться лише коли блок карти з'являється біля екрана (maps.js); на мобільних карта прихована — не вантажиться зовсім --}}
    <script>window.GMAPS_SRC = 'https://maps.googleapis.com/maps/api/js?language=ru&region=RU&key=AIzaSyCndp-qqA81hIeD45u32313k_MUY3um2Ds&ver=3.0';</script>
@endsection

@php
    $ogImgs = [];
    try {
        $ogImgs = is_array($ad->images) ? $ad->images : [];
    } catch (\Throwable $ogErr) {
        $ogImgs = [];
    }
    $ogPhoto = '';
    $ogMain = trim((string) ($ad->image ?? ''));
    if ($ogMain !== '' && stripos($ogMain, 'placeholder') === false) {
        $ogPhoto = $ogMain;
    }
    foreach ($ogImgs as $ogI) {
        if ($ogPhoto !== '') {
            break;
        }
        $ogI = trim((string) $ogI);
        if ($ogI !== '' && stripos($ogI, 'placeholder') === false) {
            $ogPhoto = $ogI;
            break;
        }
    }

    $ogPrice = is_numeric($ad->price ?? null) ? (float) $ad->price : 0;
    $ogCur = null;
    try {
        $ogCur = $ad->currency ?? null;
    } catch (\Throwable $ogErr) {
        $ogCur = null;
    }
    if (is_object($ogCur)) {
        $ogCur = $ogCur->code ?? ($ogCur->name ?? ($ogCur->symbol ?? null));
    }
    $ogCur = is_string($ogCur) ? trim($ogCur) : null;
    if ($ogCur !== null && $ogCur !== '') {
        $ogCurMap = ['грн' => 'UAH', 'грн.' => 'UAH', '₴' => 'UAH', '$' => 'USD', '€' => 'EUR', 'руб' => 'RUB', 'руб.' => 'RUB', '₽' => 'RUB'];
        $ogCur = $ogCurMap[mb_strtolower($ogCur)] ?? strtoupper($ogCur);
    }
    if (!$ogCur || !preg_match('/^[A-Z]{3}$/', $ogCur)) {
        $ogCur = null;
    }
    $ogHasPrice = ($ogPrice > 0 && !empty($ogCur));

    $ogBody = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) ($ad->content ?: ($ad->description ?? '')), ENT_QUOTES, 'UTF-8'))));
    $ogAdDesc = $ogBody !== '' ? \Illuminate\Support\Str::limit($ogBody, 160, '…') : '';
    if ($ogHasPrice) {
        $ogPriceText = number_format($ogPrice, 0, ',', ' ') . ' ' . $ogCur;
        $ogAdDesc = (app()->getLocale() === 'ru' ? 'Цена: ' : 'Ціна: ') . $ogPriceText . ($ogAdDesc !== '' ? '. ' . $ogAdDesc : '.');
    }
@endphp
@section('og_type', 'product')
@section('og_title', (string) ($ad->name ?? ''))
@section('og_description', $ogAdDesc)
@section('og_image', $ogPhoto)
@push('og_extra')
@if($ogHasPrice)
<meta property="product:price:amount" content="{{ number_format($ogPrice, 2, '.', '') }}">
<meta property="product:price:currency" content="{{ $ogCur }}">
@endif
@endpush

@if(!empty($sensitive) || !empty($ad->is_stale) || ($ad->is_product && $ad->stock === 'out_of_stock'))
@push('og_extra')
<meta name="robots" content="noindex, follow" />
@endpush
@endif

@section('content')
    <main class="adv-page">
        <div class="container">
            <div class="banner">
                @include('front.adsense.top')
            </div>

            {{ Breadcrumbs::render('ad.page', $ad) }}

            @if($ad->status == 'suspend')
            <div class="alert alert-success">
                {{ __('ad_page.suspended_notice') }}
            </div>
            @endif

            <div class="columns columns-nowrap">
                {{-- Product + Offer (JSON-LD) для розширених результатів і товарних оголошень Google --}}
                @php($productSchema = \App\Services\Seo\ProductSchema::forAd($ad, $prices ?? [], request()->url()))
                @if($productSchema)
                    <script type="application/ld+json">{!! json_encode($productSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
                @endif

                <aside class="column-left hidden-xs">
                    <div class="adv-img">
                        <a href="{{ $ad->image }}" data-rel="colorbox" class="colorbox group1" title="{{ $ad->name }}">
                            <img class="img-responsive" src="{{ \App\Support\Thumb::url($ad->image, 640) }}" @if($ss = \App\Support\Thumb::srcsetW($ad->image, [640, 960])) srcset="{{ $ss }}" sizes="(max-width: 767px) 100vw, 360px" @endif title="{{ $ad->name }}" alt="{{ $ad->name }}" fetchpriority="high" style="opacity: 1;" onerror="this.onerror=null;this.src='{{ asset('assets/front/img/placeholder.png') }}';">
                        </a>

                        @if($ad->images && !empty($ad->images[0]))
                            <div class="adv-imgs">
                            @foreach($ad->images as $image)
                                    <a href="{{ $image }}" id="thumb{{ $loop->iteration }}" class="colorbox group1" data-rel="colorbox" title="{{ $ad->name }} - {{ __('ad_create.image_number_suffix', ['n' => $loop->iteration]) }}">
                                        <img src="{{ \App\Support\Thumb::url($image, 320) }}" alt="{{ $ad->name . $loop->iteration }}" title="{{ $ad->name . $loop->iteration }}" width="50" height="50" loading="lazy" style="opacity: 1;" onerror="this.onerror=null;this.src='{{ asset('assets/front/img/placeholder.png') }}';">
                                    </a>
                            @endforeach
                            </div>
                        @endif
                    </div>
                    <div class="adv-info">
                        <h3>{{ __('ad_page.ad_number_label') }} <strong>№ {{ $ad->id }}</strong></h3>
                        <div class="adv-view">
                            <div><span>{{ __('ad_page.total_views_label') }}:</span> <strong>{{ $ad->total_views }}</strong></div>
                            <div><span>{{ __('ad_page.today_views_label') }}:</span> <strong>{{ $ad->today_views }}</strong></div>
                        </div>
                    </div>
                    <div class="adv-share">
                        <h3>Share &amp; Like</h3>
                        <ul class="share42init social-link">
                            <li><a href="https://twitter.com/intent/tweet?url={{ $ad->full_url }}&text={{ $ad->name }}" class="tw" target="_blank" rel="noreferrer"></a></li>
                            <li><a href="https://www.facebook.com/sharer/sharer.php?u={{ $ad->full_url }}" class="fb" target="_blank" rel="noreferrer" alt="{{ app()->getLocale() === 'ru' ? 'Доска бесплатных объявлений Addnew.biz в социальной сети Facebook' : 'Дошка безкоштовних оголошень Addnew.biz у соцмережі Facebook' }}"></a></li>
                        </ul>
                    </div>
                    <div class="banner">
                        @include('front.adsense.ad-left')
                    </div>
                    @widget('front.adTags', ['tags' => $ad->tags()->get()])

                    @if(env('APP_ENV') == 'production')
                    <div class="adv-location">
                        <div class="adv-h">{{ __('ad_page.location_label') }}:</div>

                        <div id="map" style="display: block; position: relative; overflow: hidden; min-height: 300px"></div>
                    </div>
                    @endif
                    
                </aside>
                <div class="column-content">
                    <div class="adv-title">
                        <h1><span>{{ $ad->name }}</span></h1>
                        {{--<a href="#" class="adv-bookmark" title="Добавить в избранное"></a>--}}

                        <div class="adv-img visible-xs">
                            <a href="{{ $ad->image }}" data-rel="colorbox" class="colorbox group1" title="{{ $ad->name }}">
                                <img class="img-responsive" src="{{ \App\Support\Thumb::url($ad->image, 640) }}" @if($ss = \App\Support\Thumb::srcsetW($ad->image, [640, 960])) srcset="{{ $ss }}" sizes="(max-width: 767px) 100vw, 360px" @endif title="{{ $ad->name }}" alt="{{ $ad->name }}" fetchpriority="high" style="opacity: 1;" onerror="this.onerror=null;this.src='{{ asset('assets/front/img/placeholder.png') }}';">
                            </a>
                            @if($ad->images)
                                <div class="adv-imgs">
                                    @foreach($ad->images as $image)
                                        <a href="{{ $ad->image }}" id="thumb{{ $loop->iteration }}" class="colorbox group1" data-rel="colorbox" title="{{ $ad->name }} - {{ __('ad_create.image_number_suffix', ['n' => $loop->iteration]) }}"><img src="{{ \App\Support\Thumb::url($ad->image, 320) }}" alt="{{ $ad->name . $loop->iteration }}" title="{{ $ad->name . $loop->iteration }}" width="50" height="50" loading="lazy" style="opacity: 1;" onerror="this.onerror=null;this.src='{{ asset('assets/front/img/placeholder.png') }}';"></a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div class="adv-price-block">
                            <div class="adv-price-h">
                                <span>{{ __('ad_create.price_label') }}:</span>
                                @if ($prices)
                                    <div class="adv-currency">
                                        @foreach($prices as $price)
                                            <span class="{{ ($price['selected']) ? 'active' : '' }}" data-currency="{{ $price['currency'] }}">{{ $price['currency'] }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                            @if($ad->is_product && $ad->stock === 'out_of_stock')
                            <div class="adv-out-of-stock" style="display:inline-block;margin:0 0 8px;padding:4px 10px;border-radius:4px;background:#fdecea;color:#c62828;font-weight:600;font-size:14px;">{{ app()->getLocale() === 'ru' ? 'Нет в наличии' : 'Немає в наявності' }}</div>
                            @endif
                            <div class="adv-price">
                                @if ($prices)
                                    @foreach($prices as $price)
                                        <span class="{{ $price['currency'] }} {{ ($price['selected']) ? 'active' : '' }}">{{ $price['value'] }}</span>
                                        @if($price['selected'])
                                            <em class="currency-sign">{{ $price['currency'] }}</em>
                                        @endif
                                    @endforeach
                                @else
                                    <span class="active">{{ __('ad_create.free_label') }}</span>
                                @endif
                            </div>
                            @if($ad->status == 'active')
                                @include('front.partials.fav-button', ['adId' => $ad->id, 'favIds' => \App\Favorite::idsFor(auth()->id()), 'withLabel' => true])
                            @endif
                        </div>
                    </div>
                    <div class="adv-meta">
                        <ul class="adv-meta-list">
                            <li><span>{{ __('ad_create.country_label') }}:</span><a href="{{ $ad->category->url }}">{{ $ad->city->region->country->name }}</a></li>
                            <li><span>{{ __('ad_create.author_short_label') }}:</span><a href="{{ route('author', ['id'=>$ad->user->id]) }}">{{ $ad->user->username }}</a>@include('front.partials.shop-rating', ['rating' => $shop_ratings[$ad->user_id] ?? null, 'userId' => $ad->user_id, 'stacked' => true])</li>
                            <li><span>{{ __('ad_create.city_label') }}:</span><a href="{{ $ad->category->getFilteredUrl($ad->city->slug) }}">{{ $ad->city->name }}</a></li>
                            <li><span>{{ __('ad_create.date_created_label') }}:</span>{{ $ad->date_created}}</li>
                            @if(!empty($price_checked_at))
                                <li><span>{{ app()->getLocale() === 'ru' ? 'Цена проверена' : 'Ціну перевірено' }}:</span>{{ $price_checked_at->format('d.m.Y') }}</li>
                            @endif
                            <li><span>{{ __('ad_create.district_label') }}:</span><a href="{{ $ad->category->getFilteredUrl($ad->city->region->slug) }}">{{ $ad->city->region->name }}</a></li>
                            @if($ad->status == 'active')
                                <li><span>{{ __('ad_create.valid_until_label') }}:</span>{{ $ad->date_end }}</li>
                            @endif
                        </ul>
                        @if($ad->status == 'active')
                            <div class="adv-contacts">
                                <div class="adv-contacts-inner">
                                    {{-- Контакти не виводяться в HTML (захист від збору номерів шахраями): підвантажуються з route('ad.contacts') за натисканням кнопки --}}
                                    <ul class="adv-contacts-list" data-contacts-url="{{ route('ad.contacts', ['id' => $ad->id]) }}" data-csrf="{{ csrf_token() }}">
                                        <li><span>{{ __('ad_create.telephone_label') }}:</span> <a class="js-contact-phone" href="#">…</a></li>
                                        <li><span>{{ __('ad_create.email_label') }}:</span> <a class="js-contact-email" href="#">…</a></li>
                                        <li class="adv-contacts-warning" style="font-size:13px;line-height:1.4;color:#b45309;margin-top:8px;">
                                            {{ app()->getLocale() === 'ru'
                                                ? '⚠ Addnew.biz никогда не пишет в Viber/Telegram и не просит данные карты, коды из SMS или «верификацию». Такие сообщения — мошенники.'
                                                : '⚠ Addnew.biz ніколи не пише у Viber/Telegram і не просить даних картки, кодів із SMS чи «верифікації». Такі повідомлення — шахраї.' }}
                                        </li>
                                    </ul>
                                    <span class="btn-notice">{{ __('ad_create.show_contacts_button') }}</span>
                                    <script>
                                    (function () {
                                        // Скрипт стоїть після кнопки: common.js показує список через $(кнопка).prev(), тож між ними нічого не має бути
                                        var btn = document.currentScript.previousElementSibling, loaded = false;
                                        var list = btn && btn.parentNode.querySelector('.adv-contacts-list');
                                        if (!list) { return; }
                                        btn.addEventListener('click', function () {
                                            if (loaded) { return; }
                                            loaded = true;
                                            var xhr = new XMLHttpRequest();
                                            xhr.open('POST', list.getAttribute('data-contacts-url'));
                                            xhr.setRequestHeader('X-CSRF-TOKEN', list.getAttribute('data-csrf'));
                                            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                                            xhr.setRequestHeader('Accept', 'application/json');
                                            xhr.onload = function () {
                                                var d = {};
                                                try { d = JSON.parse(xhr.responseText) || {}; } catch (e) {}
                                                var phone = list.querySelector('.js-contact-phone'), email = list.querySelector('.js-contact-email');
                                                if (xhr.status === 200) {
                                                    if (d.phone) { phone.textContent = d.phone; phone.href = 'tel:' + d.phone.replace(/[^0-9+]/g, ''); } else { phone.parentNode.style.display = 'none'; }
                                                    if (d.email) { email.textContent = d.email; email.href = 'mailto:' + d.email; } else { email.parentNode.style.display = 'none'; }
                                                } else {
                                                    loaded = false;
                                                    phone.textContent = xhr.status === 429
                                                        ? '{{ app()->getLocale() === 'ru' ? 'Слишком много запросов, попробуйте через минуту' : 'Забагато запитів, спробуйте за хвилину' }}'
                                                        : '{{ app()->getLocale() === 'ru' ? 'Не удалось загрузить, обновите страницу' : 'Не вдалося завантажити, оновіть сторінку' }}';
                                                }
                                            };
                                            xhr.send();
                                        });
                                    })();
                                    </script>
                                </div>
                            </div>
                        @endif

                    </div>

                    @if( $ad->is_product )
                        <div class="shop_product">
                            <h2 class="display-inline-block">{{ __('ad_page.buy_prefix') }} <b>{{ $ad->name }}</b> {{ __('ad_page.buy_suffix') }}</h2>
                            <a href="{{ route('ad.trackShopLink', ['id' => $ad->id]) }}" target="_blank" rel="nofollow noopener" class="btn btn-success pull-right">{{ __('ad_page.goto_shop_button') }}</a>
                            @if(!empty($shop_ratings[$ad->user_id]))
                                <div style="clear: both;"></div>
                                <p class="shop-rating-line" style="margin:10px 0 0;">{{ $ad->user->username }} @include('front.partials.shop-rating', ['rating' => $shop_ratings[$ad->user_id], 'userId' => $ad->user_id])</p>
                            @endif
                            @if($shopDelivery = \App\Services\ShopDelivery::forShop($ad->user))
                                <div style="clear: both;"></div>
                                @include('front.partials.shop-delivery', ['delivery' => $shopDelivery, 'compact' => true])
                            @endif


                            <p style="padding-top: 20px">{{ __('ad_page.other_sellers_prefix') }} <b>{{ $ad->name }}</b></p>

                            @if($same_products->isNotEmpty())
                                <div class="other-sellers" style="margin-bottom: 30px">
                                    <div class="seller">
                                        <div class="product-name">
                                            {{ __('ad_page.product_col') }}
                                        </div>
                                        <div class="seller-name">
                                            {{ __('ad_page.seller_col') }}
                                        </div>
                                        <div class="product-price">
                                            {{ __('ad_create.price_label') }}
                                        </div>
                                        <div class="product-view text-right">
                                            {{ __('ad_page.view_col') }}
                                        </div>
                                    </div>
                                    @foreach($same_products as $same_product)
                                        <div class="seller">
                                            <div class="product-name">
                                                {{ $same_product->name }}
                                            </div>
                                            <div class="seller-name">
                                                {{ $same_product->user->username }}
                                                @include('front.partials.shop-rating', ['rating' => $shop_ratings[$same_product->user_id] ?? null, 'userId' => $same_product->user_id, 'stacked' => true])
                                            </div>
                                            <div class="product-price">
                                                {{ $same_product->price }} {{ $same_product->currency->symbol }}
                                            </div>
                                            <div class="product-view text-right">
                                                <a href="{{ route('ad.page', ['slug' => $same_product->slug]) }}" class="btn btn-success">{{ __('ad_page.view_button') }}</a>
                                            </div>
                                        </div>
                                        <div style="min-height: 30px"></div>
                                        @include('front.adsense.ad-after-product')
                                    @endforeach

                                </div>
                            @endif


                        </div>
                    @endif


                    @if(!empty($price_chart))
                        @include('front.ad.price-history', ['chart' => $price_chart])
                    @endif

                    <div class="adv-description">
                        <div class="adv-h">{{ __('ad_create.content_label') }}</div>
                        <p>{!! nl2br(e($ad->content, false)) !!}</p>
                    </div>



                    <div class="banner">
                        @include('front.adsense.ad-middle')
                    </div>

                    @if ($ad->email)
                    <div class="adv-callback">
                        <div class="adv-h">{{ __('ad_page.contact_heading') }}:</div>

                        @if(session()->has('success'))
                            <div class="alert alert-success">
                                {{ session()->get('success') }}
                            </div>
                        @endif

                        @if ($errors->any())
                            <div class="alert alert-danger">
                                <ul style="padding: 0 0 0 10px;margin: 0;">
                                    @foreach ($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <form class="form-contact columns" action="{{ action('Front\Ad\Ad@message', ['slug' => $ad->slug]) }}" method="post" enctype="multipart/form-data">
                            @csrf
                            <div class="form-message">
                                <i class="icon icon-mail"></i>
                                <span>{{ __('ad_page.contact_form_intro') }}</span>
                            </div>

                            <div class="col-2">
                                <div class="form-group">
                                    <label>{{ __('ad_page.name_field_label') }}</label>
                                    <input type="text" name="name" value="{{ old('name') }}" class="form-control required" aria-required="true">
                                </div>
                            </div>
                            <div class="col-2">
                                <div class="form-group">
                                    <label>{{ __('ad_page.mail_field_label') }}</label>
                                    <input type="text" name="email" value="{{ old('email') }}" class="form-control required" aria-required="true">
                                </div>
                            </div>
                            <div class="col-1">
                                <div class="form-group">
                                    <label>{{ __('ad_page.message_field_label') }}</label>
                                    <textarea class="form-control required" name="message" aria-required="true">{{ old('message') }}</textarea>
                                </div>
                            </div>
                            <div class="col-1">
                                <div class="form-action">
                                    <button name="submit" type="submit" class="btn-form" value="{{ __('ad_page.send_request_button') }}">
                                        <i class="icon icon-plane"></i>
                                        <span class="btn-text">{{ __('ad_page.send_request_button') }}</span>
                                    </button>
                                </div>
                            </div>
                        </form>

                    </div>
                    @endif

                </div> <!-- column-content -->
            </div> <!-- columns -->

            <div class="show-more">
                <section class="show-more__text">
                    {!! $meta['description']  !!}
                </section>
                <div class="show-more__shadow"></div>
                <span class="show-more__btn btn-show">{{ __('front.show_more') }}</span>
            </div>

            @if($related)
                <section>
                    <p class="section-heading">{{ __('ad_page.related_ads_heading') }}</p>
                    <div class="related-ads">
                        @foreach($related as $related_ad)
                        <div class="related-ad">
                            <div class="image">
                                <a href="{{ $related_ad->url }}" title="{{ $related_ad->name }}">
                                    <img src="{{ \App\Support\Thumb::url($related_ad->image, 320) }}" @if($ss = \App\Support\Thumb::srcset($related_ad->image, 320)) srcset="{{ $ss }}" @endif alt="{{ $related_ad->name }}" class="img-responsive" loading="lazy" onerror="this.onerror=null;this.src='{{ asset('assets/front/img/placeholder.png') }}';">
                                </a>
                            </div>
                            <div class="price">100 грн <span class="city">Днепропетровск</span></div>
                            <a href="{{ $related_ad->url }}" title="{{ $related_ad->name }}" class="ad-heading">{{ $related_ad->name }}</a>
                        </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </div> <!-- container -->
    </main>
@endsection

@section('script')
    @if (env('APP_ENV') == 'production')
    <script>
        window.addressFallback = '{{ $ad->city->region->country->name }}, {{ $ad->city->name }}';
        init_google_map('{{ $ad->city->region->country->name }}, {{ $ad->city->region->name }}, {{ $ad->city->name }}', '{{ $ad->name }}');
    </script>
    @endif
    <script>
        (function () {
            var adId = {{ $ad->id }};

            // Клік "Показати контакти" — трекінг, без впливу на існуючу
            // поведінку кнопки (просто одна додаткова fetch-подія поруч).
            var contactsBtn = document.querySelector('.btn-notice');
            if (contactsBtn) {
                contactsBtn.addEventListener('click', function () {
                    fetch('/api/track/product/' + adId, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ event: 'click_contacts' })
                    }).catch(function () {});
                });
            }

            // Орієнтовний час на сторінці — надсилається через sendBeacon
            // при виході (надійніше за звичайний AJAX, бо гарантовано
            // встигає відправитись навіть коли сторінка вже закривається).
            var startTime = Date.now();
            var sent = false;

            function sendDuration() {
                if (sent) return;
                sent = true;
                var seconds = Math.round((Date.now() - startTime) / 1000);
                if (seconds < 1) return;

                var data = JSON.stringify({ seconds: seconds });
                if (navigator.sendBeacon) {
                    var blob = new Blob([data], { type: 'application/json' });
                    navigator.sendBeacon('/api/track/product/' + adId + '/duration', blob);
                }
            }

            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'hidden') {
                    sendDuration();
                }
            });
            window.addEventListener('pagehide', sendDuration);
        })();
    </script>
@endsection
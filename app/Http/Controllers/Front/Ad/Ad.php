<?php

namespace App\Http\Controllers\Front\Ad;

use App\AdCategory;
use App\AdCity;
use App\AdCountry;
use App\AdCurrency;
use App\AdRegion;
use App\AdTag;
use App\Http\Controllers\Controller;

use App\Http\Controllers\Front\User\Auth\RegisterController;
use App\Mail\AdDetails;
use App\Mail\UserPasswordDetails;
use App\SeoField;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class Ad extends Controller
{
    /**
     * Страница объявления
     * @param $ad
     * @return $this
     */
    public function page($ad) {
        $ad = \App\Ad::where('slug', '=', $ad)->first();
        if (!$ad) abort(404);
        if ((int) ($ad->getAttributes()['status'] ?? 0) !== 1 && !(Auth::check() && (Auth::id() == $ad->user_id || Auth::user()->is_admin))) abort(404);

        $user = User::where('id', '=', $ad['user_id'])->first();
        if (!$user) abort(404);

        // Обмеження "тільки Україна" прибрано — сайт тепер показує товари з будь-якої країни.

        // Новий, дедуплікований облік переглядів (для статистики магазину) —
        // окремо від старого простого лічильника нижче, який лишаємо без
        // змін, бо він уже показується на сторінці.
        \App\ProductView::record($ad->id, request()->ip(), 'view');

        // Обновляем счетчик просмотров объявлений
        // Просмотры сегодня
        if(!Carbon::now()->isSameAs('d.m.Y', $ad->updated_at)) {
            $ad->today_views = 1; // Обнулим если сегодня новый день
        } else {
            $ad->today_views++;
        }
        // Просмотры всего
        $ad->total_views++;

        $ad->save();

        // SEO поля
        if ($ad->is_product) {
            $seo_field = SeoField::where('index', 'ad-product')->first();
        } else {
            $seo_field = SeoField::where('index', 'ad')->first();
        }

        if ($seo_field) {
            $entity_values = [
                '---name---'                => $ad->name ?? '',
                '---price---'               => $ad->formatted_price ?? '',
                '---city_name---'           => $ad->city->name ?? '',
                '---region_name---'         => $ad->city->region->name ?? '',
                '---country_name---'        => $ad->city->region->country->name ?? '',
                '---user_name---'           => $ad->user->username ?? '',
                '---user_description---'    => $ad->content ?? '',
                '---user_email---'          => $ad->email ?? '',
                '---user_telephone---'      => $ad->telephone ?? '',
                '---created_at---'          => ($ad->created_at ? $ad->created_at->format('d.m.Y H:i') : ''),
                '---updated_at---'          => ($ad->updated_at ? $ad->updated_at->format('d.m.Y H:i') : ''),
            ];
            $meta = [
                'meta_title' => ((bool)$ad->meta_title) ? $ad->meta_title : strtr($seo_field->meta_title, $entity_values),
                'meta_description' => ((bool)$ad->meta_description) ? $ad->meta_description : strtr($seo_field->meta_description, $entity_values),
                'description' => strtr($seo_field->description, $entity_values)
            ];

        } else {
            $meta = [
                'meta_title' => $ad->meta_title,
                'meta_description' => $ad->meta_description,
                'description' => '',
            ];
        }
        // Стоимость
        $prices = $this->pricesInCurrencies($ad['price'], $ad['currency_id'], AdCurrency::all());

        $currentSensitive = \App\Services\SeoRules::isSensitiveAd($ad);
        $related_ads = \App\Ad::with(['user', 'currency'])
            ->where('category_id', $ad->category_id)
            ->when(!$currentSensitive, function ($q) {
                $q->where('is_sensitive', 0);
            })
            ->where('id', '<', $ad->id)
            ->orderBy('created_at', 'desc')
            ->groupBy('user_id')
            ->take(6)
            ->get();

        // Той самий товар в інших продавців: за штрихкодом (gtin) або бренд+артикул
        $same_products = collect([]);
        $hasBrandCode = !empty($ad->code) && !empty($ad->brand);
        if ($ad->is_product && ($hasBrandCode || !empty($ad->gtin))) {
            $same_products = \App\Ad::with(['user', 'currency'])
                ->where('status', 1)
                ->where('id', '!=', $ad->id)
                ->where('user_id', '!=', $ad->user_id)
                ->where('is_sensitive', 0)
                ->where(function ($q) use ($ad, $hasBrandCode) {
                    if (!empty($ad->gtin)) {
                        $q->orWhere('gtin', $ad->gtin);
                    }
                    if ($hasBrandCode) {
                        $q->orWhere(function ($q) use ($ad) {
                            $q->where('code', $ad->code)->where('brand', $ad->brand);
                        });
                    }
                })
                ->limit(20)
                ->get();
        }
        // Дата останньої успішної перевірки ціни (для імпортованих товарів)
        $priceCheckedAt = null;
        if ($ad->is_product) {
            // Показуємо лише якщо в ОСТАННІЙ успішній перевірці ціну реально знайдено (не «розпродано»)
            $last = \App\ProductPriceCheck::where('ad_id', $ad->id)->where('status', 'success')->orderBy('checked_at', 'desc')->first();
            $priceCheckedAt = ($last && $last->found_price !== null && $last->checked_at) ? \Carbon\Carbon::parse($last->checked_at) : null;
        }

        // Рейтинги продавця й «Інших продавців» — одним запитом (з кешем)
        $shopRatings = \App\Services\ShopRating::forUsers(
            array_merge([$ad->user_id], $same_products->pluck('user_id')->all())
        );

        // Чутливий вміст (інтим, стероїди, кодграбери, продаж акаунтів): noindex + без AdSense
        $sensitive = $currentSensitive;
        if ($sensitive) {
            \App\Http\AdSense::disable();
        }

        return view('front.ad.ad')->with([
            'sensitive' => $sensitive,
            'shop_ratings' => $shopRatings,
            'price_checked_at' => $priceCheckedAt,
            'price_chart' => \App\AdPriceHistory::chartFor($ad),
            'ad' => $ad,
            'same_products' => $same_products,
            'related' => $related_ads,
            'prices' => $prices,
            'meta' => $meta
        ]);
    }

    /**
     * Трекінг кліку "Перейти в інтернет-магазин" з гарантованим редиректом
     * на реальне джерело товару. Обгортка навколо прямого посилання —
     * так клік фіксується надійно на сервері, незалежно від того, чи
     * спрацює клієнтський JS.
     */
    public function trackShopLinkRedirect($id)
    {
        $ad = \App\Ad::find($id);
        if (!$ad || empty($ad->source_url)) {
            abort(404);
        }

        \App\ProductView::record($ad->id, request()->ip(), 'click_shop_link');

        return redirect($ad->source_url);
    }

    /**
     * Шаг 1 добавления объявления
     * @param Request $request
     * @return $this|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function create_step_category(Request $request) {

        // Валидация, сохранение данных и переход к следующему шагу
        if ($request->method() == 'POST') {
            $errors = [
                'category_id.required' => "Категория не выбрана",
                'category_id.exists' => "Выберите категорию!",
            ];

            $request->validate([
                'category_id' => 'required|integer|exists:ad_categories,id',
            ], $errors);

            $request->session()->put('ad.category_id', $request->get('category_id'));

            return redirect(route('ad.step.details'));
        }

        $data['parent_categories'] = AdCategory::select(['id', 'name'])
            ->where('parent_id', 0)
            ->get()
            ->toArray();


        $data['selected_parent_id'] = null;
        $data['children_categories'] = null;
        $data['selected_child_id'] = null;

        if($request->session()->has('ad.category_id')) {
            $selected_category = AdCategory::find($request->session()->get('ad.category_id'));

            if (!$selected_category) {
                // Категорію видалили, поки користувач заповнював форму
                $request->session()->forget('ad.category_id');
            } elseif ($selected_category->parent) {
                $data['selected_parent_id'] = $selected_category->parent->id;
                $data['children_categories'] = $selected_category->parent->children->toArray();
                $data['selected_child_id'] = $selected_category->id;
            } else {
                $data['selected_parent_id'] = $selected_category->id;
            }

        }

        return view('front.ad.create_step_1')->with($data);
    }

    /**
     * Шаг 2 Добавления объявления
     * @param Request $request
     * @return $this
     */
    public function  create_step_details(Request $request) {

        // Значения по умолчанию
        // Категория
        if (!$request->session()->has('ad.category_id')) {
            return redirect(route('ad.step.category'));
        }

        if ($request->method() == 'POST') {
            $errors = $this->validationMessages();

            $request->validate([
                'author' => 'sometimes|required|min:3',
                'telephone' => 'required|min:6',
                'city_id' => 'required|exists:ad_cities,id',
                'email' => 'sometimes|required|email|not_from_block_list',
                'name' => 'required|min:6|not_stop_word',
                'content' => 'required|min:70|not_stop_word',
                'tags' => 'required|min:3',
                'image' => 'required',
                'image.*' => 'image|max:1024|mimes:jpg,jpeg,bmp,png',
                'price' => 'required|numeric',
                'currency_id' => 'required|integer|exists:ad_currencies,id',
            ], $errors);

            $request->session()->put('ad.author', $request->get('author'));
            $request->session()->put('ad.telephone', $request->get('telephone'));
            $request->session()->put('ad.email', $request->get('email'));
            $request->session()->put('ad.city_id', $request->get('city_id'));
            $request->session()->put('ad.name', $request->get('name'));
            $request->session()->put('ad.tags', $request->get('tags'));
            $request->session()->put('ad.content', $request->get('content'));
            $request->session()->put('ad.price', $request->get('price'));
            $request->session()->put('ad.currency_id', $request->get('currency_id'));

            if ($request->hasFile('image')) {
                if ($request->session()->has('ad.images')) {
                    $request->session()->remove('ad.images');
                }
                // Унікальна папка: інакше два оголошення, створені в одну
                // секунду, перезаписували б фото одне одного (0.jpg, 1.jpg…).
                $dir = 'ads/' . time() . '-' . Str::random(8);
                foreach ($request->file('image') as $key => $image) {
                    $filename = $key . '.' . $image->extension();
                    $filepath = $dir . '/' . $filename;
                    $image->storeAs('public', $filepath);
                    $request->session()->push('ad.images', $filepath);
                }
            }

            return redirect(route('ad.step.preview'));
        }

        $data['category'] = AdCategory::find($request->session()->get('ad.category_id'));

        $user = Auth::user();
        $data['author'] = $this->stepValue($request, 'author', $user ? $user->username : '');
        $data['telephone'] = $this->stepValue($request, 'telephone', $user ? $user->telephone : '');
        $data['email'] = $this->stepValue($request, 'email', $user ? $user->email : '');
        $data['name'] = $this->stepValue($request, 'name');
        $data['content'] = $this->stepValue($request, 'content');
        $data['price'] = $this->stepValue($request, 'price');
        $data['currency_id'] = $this->stepValue($request, 'currency_id');

        $tags = $this->stepValue($request, 'tags');
        $data['tags'] = $tags !== '' ? json_encode(explode(',', $tags)) : '';

        $data['currencies'] = AdCurrency::select(['id', 'code'])->get()->toArray();

        $data['countries'] = AdCountry::select(['id', 'name'])->get()->toArray();

        $city = null;
        $city_id = 0;

        if ($request->session()->get('ad.city_id') || old('city_id')) {
            $city_id = $request->session()->get('ad.city_id') ?? old('city_id') ?? 9474; // по умолчанию - киев
            $city = AdCity::find($city_id);
            $country_id = optional(optional(optional($city)->region)->country)->id ?? 62;
            if (!optional($city)->region) {
                $city = null;
            }
        } else {
            $country_id = old('country_id') ?? 62; // По умолчанию - украина
        }

        $data['country_id'] = $country_id;

        if ($country_id) {
            $data['regions'] = AdRegion::select(['id', 'name'])->where('country_id', $country_id)->get()->toArray();
        } else {
            $data['regions'] = null;
        }

        if ($city) {
            $region_id = $city->region->id;
        } else {
            $region_id = old('region_id') ?? 642; // по умолчанию - киевская обл
        }

        $data['region_id'] = $region_id;

        if ($region_id) {
            $data['cities'] = AdCity::select(['id', 'name'])->where('region_id', $region_id)->get()->toArray();
        } else {
            $data['cities'] = null;
        }

        $data['city_id'] = $city_id;

        return view('front.ad.create_step_2')->with($data);
    }

    /**
     * Шаг 3 Добавления объявления
     * @param Request $request
     * @return $this|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function  create_step_preview(Request $request)
    {
        if (!$request->session()->has('ad')) {
            return redirect(route('ad.step.details'));
        }

        $ad = $request->session()->get('ad');

        $data['preview']['name'] = $ad['name'];
        $data['preview']['author'] = (Auth::check()) ? Auth::user()->username : $ad['author'];
        $data['preview']['telephone'] = $ad['telephone'];
        $data['preview']['email'] = (Auth::check()) ? Auth::user()->email : $ad['email'];
        $data['preview']['content'] = $ad['content'];
        $data['preview']['city'] = AdCity::find($ad['city_id']);


        $currencies = AdCurrency::all();
        $data['preview']['currencies'] = $currencies;
        $data['preview']['prices'] = $this->pricesInCurrencies($ad['price'], $ad['currency_id'], $currencies);


        $data['preview']['image'] = '';
        $data['preview']['images'] = [];

        foreach ($ad['images'] as $key => $image) {
            if ($key == 0) {
                $data['preview']['image'] = asset('storage/' . $image);
            } else {
                $data['preview']['images'][] = asset('storage/' . $image);
            }
        }

        return view('front.ad.create_step_3')->with($data);
    }

    /**
     * Шаг 4 Добавления объявления
     * @return \Illuminate\Contracts\View\Factory|\Illuminate\View\View
     */
    public function  create_step_success(Request $request) {
        // Раніше ad_id накопичувався в сесії масивом, і ->first() показував
        // найстаріше з оголошень; беремо останнє створене.
        $adId = $request->session()->get('ad_id');
        if (is_array($adId)) {
            $adId = end($adId);
        }

        $data['ad'] = $adId ? \App\Ad::find($adId) : null;
        if (!$data['ad']) {
            return redirect(route('ad.step.category'));
        }

        return view('front.ad.create_step_4')->with($data);
    }

    /**
     * Обработчик формы создания объявления
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function add(Request $request) {
        if (!$request->session()->has('ad')) {
            return redirect(route('ad.step.details'));
        }


        $ad = $request->session()->get('ad');
        $ad['email'] = (Auth::check()) ? Auth::user()->email : $ad['email'];
        $ad['author'] = (Auth::check()) ? Auth::user()->username : $ad['author'];


        $errors = $this->validationMessages();



        $validator = Validator::make($ad, [
            'category_id' => 'required|integer|exists:ad_categories,id',
            'author' => 'sometimes|required|min:3',
            'telephone' => 'required|min:6',
            'city_id' => 'required|exists:ad_cities,id',
            'email' => 'required|required|email|not_from_block_list',
            'name' => 'required|min:6|not_stop_word',
            'content' => 'required|min:70|not_stop_word',
            'images' => 'required',
            'price' => 'required|numeric',
            'currency_id' => 'required|integer|exists:ad_currencies,id',
        ], $errors);

        if (!$validator->fails()) {
            // Зарегистрируем юзера
            if (!Auth::check()) {
                $user = User::where('email', $ad['email'])->first();
                if (!$user) {
                    // User password
                    $custom_password = Str::random(8);

                    // Notify user
                    Mail::to($ad['email'])->send(new UserPasswordDetails($ad['email'], $custom_password));

                    // Register user
                    $user = User::create([
                        'email' => $ad['email'],
                        'username' => $ad['author'],
                        'password' => Hash::make($custom_password),
                    ]);

                    Auth::login($user);
                } else {
                    return response()->json([
                        'auth' => 'required',
                    ]);
                }
            } else {
                $user = Auth::user();
            }

            // Добавить в MailChimp
            $email = $ad['email'];

            \App\Services\MailchimpSubscriber::subscribe($email);
            
            // Добавить объявление
            $ad['user_id'] = $user->id;
            $ad['name'] = strip_tags($ad['name']);
            $ad['slug'] = null;
            $ad['content'] = strip_tags($ad['content']);
            $ad['price'] = (float)$ad['price'];
            $ad['telephone'] = strip_tags($ad['telephone']);
            $ad['email'] = strip_tags($ad['email']);

            $disk = Storage::disk('s3');

            $images = [];
            foreach ($ad['images'] as $key => $image) {
                //ошибка
                if (!$disk->exists($image)) {
                    $disk->put($image, Storage::get('public/'. $image), 'public');
                }

                if ($key == 0) {
                    $ad['image'] = $disk->url($image);
                } else {
                    $images[] = $disk->url($image);
                }
            }

            $ad['images'] = $images;

            $ad_model = \App\Ad::create($ad);

            // Сохранить теги
            $tags_to_attach = $this->tagIdsFromString($ad['tags']);

            if ($tags_to_attach) {
                $ad_model->tags()->attach($tags_to_attach);
            }

            $request->session()->remove('ad');

            $request->session()->put('ad_id', $ad_model->id);

            return response()->json(['redirect' => route('ad.step.success')]);

        } else {
            return response()->json(['errors' => $validator->errors()]);
        }
    }


    /**
     * Обработчик для отправки сообщения пользователю
     * @param $slug
     * @param Request $request
     * @return $this
     */
    public function message($slug, Request $request) {

        $errors = [
            'name.required' => 'Для отправки сообщения автору - введите свое имя.',
            'name.min' => 'Минимальная длина для поля имени составлеят :min символа',
            'message.required' => 'Текст сообщения не может быть пустым',
            'message.min' => 'Минимальная длина для поля сообщения составлеят :min символа',
            'email.*' => 'Введите email!',
        ];

        $request->validate([
            'name' => 'required|min:3',
            'message' => 'required|min:30',
            'email' => 'required|email',
        ], $errors);

        $ad = \App\Ad::where('slug', '=', $slug)->first();
        if (!$ad || !$ad->email) abort(404);

        $data = [
            'ad_name' => $ad->name,
            'email' => $request->get('email'),
            'message' => $request->get('message'),
            'name' => $request->get('name'),
        ];

        Mail::to($ad->email)->send(new AdDetails($data));

        return redirect()->back()->with('success', 'Сообщение отправлено автору!');
    }

    /**
     * Изменить статус объявления
     * @param $ad_id
     * @param $status_id
     * @return $this
     */
    public function changeStatus($ad_id, $status_id) {
        // 0 — призупинено, 1 — активне, 2 — архів; інші значення не приймаємо
        if ($ad_id && in_array((int) $status_id, [0, 1, 2], true)) {
            $ad = Auth::user()->ads()->whereId($ad_id)->first();
            if ($ad) {
                $ad->date_active = date('Y-m-d H:i:s');
                $ad->status = (int)$status_id;
                $ad->save();
                return redirect()->back()->with('success', 'Статус объявления изменен.');
            }
        }

        return redirect()->back()->with('error', 'Не удалось изменить статус :(');
    }

    public function edit($id) {
        $ad = Auth::user()->ads()->where('id', $id)->first();
        if (!$ad) return redirect()->back()->with('error', 'Не удалось найти объявление. Повторите попытку позже!');

        $tags = (old('tags')) ? json_encode(explode(',', old('tags'))) : json_encode($ad->tags()->pluck('name'));

        $data['id'] = $ad->id;
        $data['name'] = old('name') ?? $ad->name;
        $data['email'] = old('email') ?? $ad->email;
        $data['telephone'] = old('telephone') ?? $ad->telephone;
        $data['tags'] = $tags;
        $data['content'] = old('content') ?? $ad->content;
        $data['price'] = old('price') ?? $ad->price;
        $data['currency_id'] = old('currency_id') ?? $ad->currency_id;


        $data['currencies'] = AdCurrency::select(['id', 'code'])->get()->toArray();

        return view('front.ad.ad-edit')->with($data);
    }

    public function update($ad_id, Request $request) {


        $errors = $this->validationMessages();

        $request->validate([
            'telephone' => 'required|min:6',
            'email' => 'required|email',
            'name' => 'required|min:6|not_stop_word',
            'content' => 'required|min:70|not_stop_word',
            'image.*' => 'nullable|sometimes|image|max:1024|mimes:jpg,jpeg,bmp,png',
            'price' => 'required|numeric',
            'currency_id' => 'required|integer|exists:ad_currencies,id',
        ], $errors);



        $ad = Auth::user()->ads()->where('id', $ad_id)->first();

        if (!$ad) return redirect()->back()->with('error', 'Не удалось найти объявление. Повторите попытку позже!');

        // Так само, як при створенні (add): контент виводиться на сторінці
        // оголошення без екранування, тож HTML-теги прибираємо.
        $ad->name = strip_tags($request->get('name'));
        $ad->telephone = strip_tags($request->get('telephone'));
        $ad->email = strip_tags($request->get('email'));
        $ad->content = strip_tags($request->get('content'));
        $ad->price = $request->get('price');
        $ad->currency_id = $request->get('currency_id');


        $ad->tags()->detach();
        $tags_to_attach = $this->tagIdsFromString($request->get('tags'));

        if ($tags_to_attach) {
            $ad->tags()->attach($tags_to_attach);
        }


        // Сохраняем изображения
        if ($request->hasFile('image')) {
            $disk = Storage::disk('s3');

            foreach (array_merge([$ad->image], (array) $ad->images) as $_image) {
                $path = $_image ? parse_url($_image, PHP_URL_PATH) : null;
                if ($path && $disk->exists($path)) {
                    $disk->delete($path);
                }
            }

            $images = [];

            $dir = 'ads/' . time() . '-' . Str::random(8);
            foreach ($request->file('image') as $key => $image) {
                $filename = $key . '.' . $image->extension();
                $filepath = $dir . '/' . $filename;

                $disk->putFileAs($dir, $image, $filename, 'public');

                if ($key == 0) {
                    $ad->image = $disk->url($filepath);
                } else {
                    $images[] = $disk->url($filepath);
                }
            }

            $ad->images = $images;

        }

        $ad->save();

        return redirect(route('profile.ads'))->with('success', 'Объявление отредактировано!');
    }

    /**
     * Удаление объявления
     * @param null $id
     * @return $this
     */
    public function delete($id = null) {
        if ($id) {
            $ad = Auth::user()->ads()->whereId($id)->first();
            if ($ad) {
                $ad->delete();
                return redirect()->back()->with('success', 'Объявление удалено.');
            }
        }

        return redirect()->back()->with('error', 'Ошибка удаления объявления!');
    }

    /**
     * Значення поля форми кроку 2: збережене в сесії → old() → $fallback
     */
    private function stepValue(Request $request, string $field, $fallback = '')
    {
        if ($request->session()->has('ad.' . $field)) {
            return $request->session()->get('ad.' . $field);
        }

        return old($field) ?: $fallback;
    }

    /**
     * Ціна оголошення в усіх валютах (для перемикача валют на сторінці)
     */
    private function pricesInCurrencies($price, $currencyId, $currencies): array
    {
        $base = 0;
        if ($price) {
            foreach ($currencies as $currency) {
                if ($currency->id == $currencyId) {
                    $base = (float) $price * (float) $currency->rate;
                }
            }
        }

        $prices = [];
        if ($base) {
            foreach ($currencies as $currency) {
                $prices[] = [
                    'currency' => $currency['code'],
                    'symbol' => $currency['symbol'],
                    'value' => (int) ($base / $currency['rate']),
                    'selected' => ($currency->id == $currencyId)
                ];
            }
        }

        return $prices;
    }

    /**
     * ID тегів з рядка «тег1, тег2»; відсутні теги створюються
     */
    private function tagIdsFromString($tags): array
    {
        $names = array_unique(array_filter(array_map('trim', explode(',', (string) $tags))));
        if (!$names) {
            return [];
        }

        $existing = AdTag::whereIn('name', $names)->pluck('name')->all();
        foreach (array_diff($names, $existing) as $name) {
            AdTag::create(['name' => $name, 'slug' => null]);
        }

        return AdTag::whereIn('name', $names)->pluck('id')->toArray();
    }

    /**
     * Повідомлення валідації для форм створення й редагування оголошення
     */
    private function validationMessages(): array
    {
        return [
            'author.required' => 'Введите имя автора объявления',
            'author.min' => 'Имя автора не может быть короче :min символов',
            'telephone.required' => 'Введите номер телефона',
            'telephone.min' => 'Номер телефона не может быть короче :min символов',
            'city_id.required' => 'Выберите страну, регион и город!',
            'city_id.exists' => 'Ошибка выбора города.',
            'email.required' => 'Введите свой email!',
            'email.email' => 'Введите свой email!',
            'name.required' => 'Введите название объявления!',
            'name.min' => 'Минимальная длина названия объявления не может быть короче :min символов',
            'name.not_stop_word' => 'Название объявления содержит запрещенное слово.',
            'content.required' => 'Введите описание объявления!',
            'content.min' => 'Минимальная длина описания не может быть короче :min символов',
            'content.not_stop_word' => 'Описание объявления содержит запрещенное слово.',
            'tags.required' => 'Введите метки объявления!',
            'tags.min' => 'Минимальная длина метки не может быть короче :min символов',
            'image.required' => 'Выберите минимум одно изображение!',
            'image.*.image' => 'Недопустимый формат изображения!',
            'image.*.mimes' => 'Недопустимый формат изображения!',
            'image.*.max' => 'Недопустимый размер файла. Максимально доступный размер :min байт',
            'price.*' => 'Введите цену товара / услуги или установите 0, если оно бесплатно!',
            'currency_id.*' => 'Выберите валюту из списка!',
        ];
    }
}

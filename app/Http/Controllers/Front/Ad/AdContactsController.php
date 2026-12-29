<?php

namespace App\Http\Controllers\Front\Ad;

use App\Ad;
use App\Http\Controllers\Controller;

/**
 * POST /ad-contacts/{id} — телефон і email продавця для кнопки «Показати контакти».
 *
 * З 29.12.2026 контакти не виводяться в HTML сторінки оголошення: шахраї розсилали продавцям
 * повідомлення у Viber від імені «служби підтримки Addnew.biz», а номери, найімовірніше, збирали
 * скрейпери зі сторінок оголошень. Тепер контакти віддаються лише за POST із CSRF-токеном сесії
 * (тобто з відкритої в браузері сторінки) і з лімітом запитів на IP (throttle у маршруті).
 */
class AdContactsController extends Controller
{
    public function show(int $id)
    {
        $ad = Ad::with('user')->find($id);
        if (!$ad || $ad->status != 'active') {
            return response()->json(['error' => 'not_found'], 404);
        }

        $phone = $ad->is_product ? optional($ad->user)->telephone : $ad->telephone;
        $email = $ad->email;

        return response()->json([
            'phone' => $phone ? (string) $phone : null,
            'email' => $email ? (string) $email : null,
        ], 200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}

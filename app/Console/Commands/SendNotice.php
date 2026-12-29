<?php

namespace App\Console\Commands;

use App\Mail\ShopAdminMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * php artisan notices:send scam-warning [--apply] [--limit=100]
 *
 * Службова розсилка продавцям: усім адресам з активних оголошень (ads.email) і власникам активних оголошень
 * (users.email), крім заблокованих (blocked_emails) і службових адрес addnew.biz. Розсилає партіями по --limit
 * листів за запуск (ліміт пошти хостингу), кому вже надіслано — пам'ятає в notice_sends. Без --apply —
 * лише показує, скільки адрес лишилось.
 *
 * scam-warning (29.12.2026): шахраї пишуть продавцям у Viber від імені «служби підтримки Addnew.biz».
 */
class SendNotice extends Command
{
    protected $signature = 'notices:send {notice} {--apply} {--limit=100}';

    protected $description = 'Службова розсилка продавцям партіями (напр. попередження про шахраїв)';

    const NOTICES = [
        'scam-warning' => [
            'subject' => 'Обережно: шахраї пишуть від імені Addnew.biz / Осторожно: мошенники от имени Addnew.biz',
            'body' => '<p>Доброго дня!</p>'
                . '<p>Шахраї надсилають продавцям повідомлення у <strong>Viber</strong> від імені «служби підтримки ADDNEW BIZ»: '
                . 'нібито ваше оголошення на «перевірці», треба «підтвердити» його й «пройти верифікацію», інакше дані передадуть до СБУ чи кіберполіції.</p>'
                . '<p><strong>Це шахрайство.</strong> Addnew.biz ніколи не пише у Viber чи Telegram, не проводить «верифікацію» '
                . 'і ніколи не просить даних банківської картки, кодів із SMS чи паролів.</p>'
                . '<ul><li>Не відповідайте на такі повідомлення й не переходьте за посиланнями.</li>'
                . '<li>Заблокуйте відправника й поскаржтеся в месенджері.</li>'
                . '<li>Якщо ви вже передали дані картки — одразу зверніться до свого банку.</li>'
                . '<li>Повідомити про шахрайство можна на <a href="https://cyberpolice.gov.ua">cyberpolice.gov.ua</a>.</li></ul>'
                . '<p>Зв\'язатися з нами можна лише через сторінку <a href="https://addnew.biz/contacts">«Контакти»</a> на сайті або на info@addnew.biz.</p>'
                . '<hr style="border:none;border-top:1px solid #eee;margin:20px 0;">'
                . '<p>Здравствуйте! Мошенники пишут продавцам в <strong>Viber</strong> от имени «службы поддержки ADDNEW BIZ» и просят «подтвердить» объявление '
                . 'и «пройти верификацию». <strong>Это мошенничество.</strong> Addnew.biz никогда не пишет в мессенджеры и не просит данные карты, коды из SMS или пароли. '
                . 'Не отвечайте, заблокируйте отправителя; если вы уже передали данные карты — сразу обратитесь в банк.</p>'
                . '<p>З повагою / С уважением, команда Addnew.biz</p>',
        ],
    ];

    public function handle()
    {
        $key = (string) $this->argument('notice');
        if (!isset(self::NOTICES[$key])) {
            $this->error('Невідоме повідомлення. Доступні: ' . implode(', ', array_keys(self::NOTICES)));
            return 1;
        }
        if (!Schema::hasTable('notice_sends')) {
            $this->error('Немає таблиці notice_sends — спершу php artisan migrate');
            return 1;
        }

        $all = $this->recipients();
        $done = array_flip(DB::table('notice_sends')->where('notice', $key)->pluck('email')
            ->map(function ($e) {
                return mb_strtolower($e);
            })->all());
        $left = array_values(array_filter($all, function ($e) use ($done) {
            return !isset($done[$e]);
        }));
        $limit = max(1, (int) $this->option('limit'));
        $this->info(sprintf('Адрес усього: %d, уже надіслано: %d, лишилось: %d (за цей запуск — до %d)',
            count($all), count($all) - count($left), count($left), $limit));

        if (!$this->option('apply')) {
            $this->warn('Це попередній перегляд. Щоб надіслати — з --apply.');
            return 0;
        }

        $notice = self::NOTICES[$key];
        $sent = $failed = 0;
        foreach (array_slice($left, 0, $limit) as $email) {
            $status = 'sent';
            try {
                Mail::to($email)->send(new ShopAdminMessage($notice['subject'], $notice['body']));
                $sent++;
            } catch (\Throwable $e) {
                $status = 'failed';
                $failed++;
                $this->line("  помилка {$email}: " . mb_substr($e->getMessage(), 0, 120));
            }
            DB::table('notice_sends')->insertOrIgnore([
                'notice' => $key, 'email' => $email, 'status' => $status, 'sent_at' => now(),
            ]);
        }
        $this->info("Надіслано: {$sent}, помилок: {$failed}, лишилось: " . max(0, count($left) - $sent - $failed));

        return 0;
    }

    /** Унікальні адреси продавців з активними оголошеннями, без заблокованих і службових */
    protected function recipients(): array
    {
        $emails = DB::table('ads')->where('status', 1)->whereNotNull('email')->distinct()->pluck('email')->all();
        $emails = array_merge($emails, DB::table('users')
            ->whereIn('id', DB::table('ads')->where('status', 1)->select('user_id'))
            ->whereNotNull('email')->pluck('email')->all());

        $blocked = Schema::hasTable('blocked_emails')
            ? array_flip(DB::table('blocked_emails')->pluck('mailbox')->map(function ($e) {
                return mb_strtolower(trim($e));
            })->all())
            : [];

        $out = [];
        foreach ($emails as $e) {
            $e = mb_strtolower(trim((string) $e));
            if ($e === '' || !filter_var($e, FILTER_VALIDATE_EMAIL) || isset($blocked[$e])
                || preg_match('~@addnew\.biz$~', $e)) {
                continue;
            }
            $out[$e] = true;
        }

        return array_keys($out);
    }
}

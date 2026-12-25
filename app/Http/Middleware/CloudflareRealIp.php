<?php

namespace App\Http\Middleware;

use Closure;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Сайт працює через Cloudflare (з 25.12.2026): REMOTE_ADDR — адреса вузла Cloudflare, а справжній IP
 * відвідувача — у заголовку CF-Connecting-IP. Без цього всі відвідувачі за одним вузлом виглядали б
 * як одна адреса (ліміти реєстрації RegistrationGuard, лічильники, журнали).
 * Заголовку віримо лише тоді, коли запит справді прийшов з мережі Cloudflare — інакше його можна підробити.
 * Діапазони: https://www.cloudflare.com/ips/ (оновлювати, якщо Cloudflare їх змінить).
 */
class CloudflareRealIp
{
    const RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public function handle($request, Closure $next)
    {
        $remote = (string) $request->server->get('REMOTE_ADDR', '');
        $real = trim((string) $request->headers->get('CF-Connecting-IP', ''));
        if ($remote !== '' && $real !== '' && filter_var($real, FILTER_VALIDATE_IP)
            && IpUtils::checkIp($remote, self::RANGES)) {
            $request->server->set('REMOTE_ADDR', $real);
            $_SERVER['REMOTE_ADDR'] = $real;
        }

        return $next($request);
    }
}

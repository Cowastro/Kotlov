<?php

namespace App\Support;

/** Turns a lead's stored first-touch source into a channel name a manager reads at a glance. */
final class LeadChannel
{
    public const NONE = 'Без источника';

    private const NETWORKS = [
        'google' => 'Google', 'yandex' => 'Яндекс', 'facebook' => 'Facebook', 'fb' => 'Facebook',
        'instagram' => 'Instagram', 'ig' => 'Instagram', 'vk' => 'ВКонтакте', 'telegram' => 'Telegram',
        'tg' => 'Telegram', 'viber' => 'Viber', 'email' => 'Рассылка', 'newsletter' => 'Рассылка',
        'deal' => 'deal.by', 'kufar' => 'Kufar', '21vek' => '21vek', 'onliner' => 'Onliner', 'tiktok' => 'TikTok',
    ];

    private const PAID = ['cpc', 'ppc', 'paid', 'cpm', 'cpa', 'display', 'banner', 'retargeting'];

    private const SEARCH_HOSTS = ['google' => 'Google — поиск', 'yandex' => 'Яндекс — поиск', 'ya' => 'Яндекс — поиск', 'bing' => 'Bing — поиск', 'duckduckgo' => 'DuckDuckGo — поиск'];

    private const SOCIAL_HOSTS = ['instagram', 'facebook', 'vk', 'ok', 't', 'telegram', 'youtube', 'tiktok', 'away.vk', 'l.instagram', 'lm.facebook', 'l.facebook', 'm.facebook'];

    public static function of(?string $utmSource, ?string $utmMedium, ?string $referrerHost): string
    {
        $source = strtolower(trim((string) $utmSource));
        $medium = strtolower(trim((string) $utmMedium));
        if ($source !== '') {
            $name = self::NETWORKS[$source] ?? $source;
            if (in_array($medium, self::PAID, true)) {
                return 'Реклама '.$name;
            }

            return $medium !== '' ? $name.' ('.$medium.')' : $name;
        }

        $host = strtolower(trim((string) $referrerHost));
        if ($host === '') {
            return self::NONE;
        }

        $labels = explode('.', $host);
        $brand = count($labels) >= 2 ? $labels[count($labels) - 2] : $host;
        if (isset(self::SEARCH_HOSTS[$brand]) || ($brand === 'com' && isset(self::SEARCH_HOSTS[$labels[0]]))) {
            return self::SEARCH_HOSTS[$brand] ?? self::SEARCH_HOSTS[$labels[0]];
        }

        $base = implode('.', array_slice($labels, 0, -1));
        if (in_array($brand, self::SOCIAL_HOSTS, true) || in_array($base, self::SOCIAL_HOSTS, true)) {
            return 'Соцсети: '.$host;
        }

        return 'Ссылка с сайта '.$host;
    }
}

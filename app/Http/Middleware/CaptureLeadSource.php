<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers where a visitor first came from (ad tags, click ids or the external site that linked to us) so that the
 * request, install request or order they leave later can be counted per channel. First touch, 30 days. A visit with
 * no source sets nothing, so a later visit from an ad still counts.
 */
class CaptureLeadSource
{
    public const COOKIE = 'lead_source';

    public const ATTRIBUTE = 'lead_source';

    public const FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'ref', 'referrer_host'];

    private const CLICK_IDS = ['gclid' => 'google', 'yclid' => 'yandex', 'fbclid' => 'facebook'];

    public function handle(Request $request, Closure $next): Response
    {
        $stored = $request->cookie(self::COOKIE);
        $source = is_string($stored) ? $this->sanitize(json_decode($stored, true)) : [];
        $fresh = $stored === null && $request->isMethod('GET') ? $this->fromLanding($request) : [];
        $request->attributes->set(self::ATTRIBUTE, $source !== [] ? $source : $fresh);

        $response = $next($request);

        if ($fresh !== [] && ($response->isSuccessful() || $response->isRedirection()) && ! $request->is('admin', 'admin/*')) {
            $response->headers->setCookie(cookie(self::COOKIE, json_encode((object) $fresh, JSON_THROW_ON_ERROR), 30 * 24 * 60, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }

    /** @return array<string, string> */
    private function fromLanding(Request $request): array
    {
        $source = $this->sanitize($request->query());
        if (! isset($source['utm_source'])) {
            foreach (self::CLICK_IDS as $param => $network) {
                if (filled($request->query($param))) {
                    $source += ['utm_source' => $network, 'utm_medium' => 'cpc'];
                    break;
                }
            }
        }

        $host = $this->externalHost((string) $request->headers->get('referer'), $request->getHost());
        if ($host !== null) {
            $source['referrer_host'] = $host;
        }

        return $source;
    }

    private function externalHost(string $referer, string $ownHost): ?string
    {
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?? '';
        if ($host === '' || strlen($host) > 120 || ! preg_match('/\A[a-z0-9.-]+\z/', $host)) {
            return null;
        }

        $own = preg_replace('/^www\./', '', strtolower($ownHost)) ?? '';
        $root = implode('.', array_slice(explode('.', $own), -2));
        if ($host === $own || $host === $root || str_ends_with($host, '.'.$root)) {
            return null;
        }

        return $host;
    }

    /** @return array<string, string> */
    private function sanitize(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $source = [];
        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? null;
            $pattern = $field === 'referrer_host' ? '/\A[a-z0-9.-]{1,120}\z/' : '/\A[a-z][a-z0-9_.-]{0,79}\z/i';
            // Campaign slugs only, excluding URLs, email addresses and phone-like strings.
            if (is_string($value) && preg_match($pattern, $value) && ! preg_match('/\d{7,}/', $value)) {
                $source[$field] = $field === 'referrer_host' ? $value : strtolower($value);
            }
        }

        return $source;
    }
}

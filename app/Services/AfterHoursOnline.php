<?php

namespace App\Services;

use App\Models\PartnerBranch;
use App\Models\Setting;

final class AfterHoursOnline
{
    public const SETTING = 'minsk_after_hours_online_enabled';

    public function enabled(): bool
    {
        return filter_var(Setting::get(self::SETTING, config('shop.after_hours_online.enabled', false) ? '1' : '0'), FILTER_VALIDATE_BOOLEAN);
    }

    public function outsideWorkingHours(): bool
    {
        $now = now(config('shop.after_hours_online.timezone', 'Europe/Minsk'));
        $hours = config('shop.after_hours_online.working_hours.'.$now->dayOfWeekIso);

        return ! $hours || $now->format('H:i') < $hours[0] || $now->format('H:i') >= $hours[1];
    }

    public function activeForCity(?string $slug): bool
    {
        return $this->enabled() && ($slug ?? 'minsk') === config('shop.after_hours_online.city_slug', 'minsk') && $this->outsideWorkingHours();
    }

    public function appliesToCurrentCity(): bool
    {
        if ((app()->runningInConsole() && ! app()->runningUnitTests()) || request()->is('admin', 'admin/*')) {
            return false;
        }
        $slug = request()->attributes->get('storefront_city_slug');
        if ($slug === null) {
            $host = request()->getHost();
            $domain = (string) config('app.base_domain', 'kotlov.by');
            $subdomain = str_ends_with($host, '.'.$domain) ? substr($host, 0, -strlen('.'.$domain)) : null;
            $slug = $subdomain && ! in_array($subdomain, ['www', 'new', 'admin'], true)
                ? $subdomain : (request()->cookie('selected_city') ?: 'minsk');
        }

        return $this->enabled() && $slug === config('shop.after_hours_online.city_slug', 'minsk');
    }

    public function active(): bool
    {
        return $this->appliesToCurrentCity() && $this->outsideWorkingHours();
    }

    public function hidesBranchPhones(PartnerBranch $branch): bool
    {
        if (! $this->enabled() || ! $this->outsideWorkingHours()
            || $branch->city?->slug !== config('shop.after_hours_online.city_slug', 'minsk')) {
            return false;
        }

        // Storefront lists may eager-load the client's display fields without its UNP.
        if ($branch->relationLoaded('client') && array_key_exists('unp', $branch->client?->getAttributes() ?? [])) {
            return $branch->client?->unp === config('shop.after_hours_online.operator_unp');
        }

        return $branch->client()->where('unp', config('shop.after_hours_online.operator_unp'))->exists();
    }
}

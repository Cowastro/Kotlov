<?php

namespace App\Services;

use App\Models\PartnerBranch;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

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
        $hours = $this->hoursForDate($now);

        return ! $hours || $now->format('H:i') < $hours[0] || $now->format('H:i') >= $hours[1];
    }

    /** @return array{0: string, 1: string}|null */
    public function hoursForDate(CarbonInterface $date): ?array
    {
        $date = CarbonImmutable::instance($date)->setTimezone($this->timezone());
        $key = $date->format('Y-m-d');
        $overrides = (array) config('shop.after_hours_online.working_hours_overrides', []);

        if (array_key_exists($key, $overrides)) {
            return $this->normalizeHours($overrides[$key]);
        }

        if (in_array($key, (array) config('shop.after_hours_online.closed_dates', []), true)) {
            return null;
        }

        return $this->normalizeHours(config('shop.after_hours_online.working_hours.'.$date->dayOfWeekIso));
    }

    public function nextOpeningAt(?CarbonInterface $from = null): ?CarbonImmutable
    {
        $now = CarbonImmutable::instance($from ?? now($this->timezone()))->setTimezone($this->timezone());

        for ($offset = 0; $offset <= 370; $offset++) {
            $date = $now->startOfDay()->addDays($offset);
            $hours = $this->hoursForDate($date);
            if (! $hours) {
                continue;
            }

            $opening = $date->setTimeFromTimeString($hours[0]);
            if ($opening->isAfter($now)) {
                return $opening;
            }
        }

        return null;
    }

    public function discountDeadlineLabel(?CarbonInterface $from = null): ?string
    {
        $now = CarbonImmutable::instance($from ?? now($this->timezone()))->setTimezone($this->timezone());
        $opening = $this->nextOpeningAt($now);
        if (! $opening) {
            return null;
        }

        $time = $opening->format('H:i');
        if ($opening->isSameDay($now)) {
            return 'Скидка действует до '.$time;
        }
        if ($opening->isSameDay($now->addDay())) {
            return 'Скидка действует до завтра, '.$time;
        }

        $days = [1 => 'понедельника', 2 => 'вторника', 3 => 'среды', 4 => 'четверга', 5 => 'пятницы', 6 => 'субботы', 7 => 'воскресенья'];

        return 'Скидка действует до '.$days[$opening->dayOfWeekIso].', '.$time;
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

    private function timezone(): string
    {
        return (string) config('shop.after_hours_online.timezone', 'Europe/Minsk');
    }

    /** @return array{0: string, 1: string}|null */
    private function normalizeHours(mixed $hours): ?array
    {
        if (! is_array($hours) || count($hours) < 2) {
            return null;
        }

        $opening = trim((string) $hours[0]);
        $closing = trim((string) $hours[1]);

        return preg_match('/^\d{2}:\d{2}$/', $opening) && preg_match('/^\d{2}:\d{2}$/', $closing)
            ? [$opening, $closing]
            : null;
    }
}

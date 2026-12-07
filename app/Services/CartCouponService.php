<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Product;
use App\Models\Setting;

class CartCouponService
{
    public const DUMPING_SETTING = 'online_order_discount_enabled';

    public function __construct(private readonly ChimneyBundlePromotion $chimneyBundlePromotion) {}

    /**
     * @return array{code: ?string, coupon: ?Coupon, discount: float, total: float, valid: bool}
     */
    public function quote(?string $code, float $subtotal, ?float $discountBase = null): array
    {
        $normalizedCode = $this->normalize($code);
        $coupon = $normalizedCode !== null
            ? Coupon::query()->where('code', $normalizedCode)->first()
            : null;
        // The global advertising switch and the scheduled Minsk offer have separate validity rules.
        $afterHours = app(AfterHoursOnline::class);
        $timeAllowed = ! $this->isOnlineOrderDiscountCode($normalizedCode)
            || ! $afterHours->appliesToCurrentCity()
            || self::onlineDiscountAlwaysPublic() || $afterHours->outsideWorkingHours();
        $valid = $coupon !== null && $coupon->isValid($subtotal) && $timeAllowed;
        $base = min($subtotal, max(0, $discountBase ?? $subtotal));
        $discount = (float) ($valid
            ? min($base, round($coupon->calculateDiscount($base), 2))
            : 0.0);

        return [
            'code' => $valid ? $normalizedCode : null,
            'coupon' => $valid ? $coupon : null,
            'discount' => $discount,
            'total' => round(max(0, $subtotal - $discount), 2),
            'valid' => $valid,
        ];
    }

    public function normalize(?string $code): ?string
    {
        $normalized = mb_strtoupper(trim((string) $code));

        return $normalized !== '' ? $normalized : null;
    }

    public function quoteForCart(?string $code, array $items): array
    {
        $subtotal = $this->subtotal($items);
        $bundle = $this->chimneyBundlePromotion->quote($items);
        $discountBase = $this->isOnlineOrderDiscountCode($code)
            ? max(0, $this->onlineOrderDiscountSubtotal($items) - $bundle['eligible_subtotal'])
            : $subtotal;

        $coupon = $this->quote($code, $subtotal, $discountBase);
        $couponDiscount = $coupon['discount'];
        $discount = round($couponDiscount + $bundle['discount'], 2);

        return array_merge($coupon, [
            'coupon_discount' => $couponDiscount,
            'bundle_discount' => $bundle['discount'],
            'bundle' => $bundle,
            'discount' => $discount,
            'total' => round(max(0, $subtotal - $discount), 2),
        ]);
    }

    public function onlineOrderDiscountSubtotal(array $items): float
    {
        $excluded = (array) config('shop.online_order_discount.excluded_category_slugs', []);
        $excludedSupplierCodes = collect(config('shop.online_order_discount.excluded_supplier_codes', []))
            ->map(fn (mixed $code): string => mb_strtolower(trim((string) $code)))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $productIds = collect($items)->pluck('id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->all();
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->get(['id', 'slug', 'price', 'manual_purchase_price_byn', 'is_sale', 'sale_campaign', 'sale_ends_at'])
            ->keyBy('id');
        // Every public sale price is final: ONLINE3 never stacks with a campaign or sale card.
        $promoIds = $products
            ->filter(fn (Product $product): bool => $product->isPublicSale())
            ->keys()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $excludedSupplierProductIds = $excludedSupplierCodes === []
            ? []
            : Product::query()
                ->whereIn('id', $productIds)
                ->where(function ($query) use ($excludedSupplierCodes): void {
                    $query->whereHas('supplierProducts.supplier', fn ($supplier) => $supplier->whereIn('code', $excludedSupplierCodes))
                        ->orWhereHas('integrationProducts.source.supplier', fn ($supplier) => $supplier->whereIn('code', $excludedSupplierCodes));
                })
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();

        return round(collect($items)
            ->filter(fn (array $item): bool => ($item['pricing_type'] ?? 'retail') !== 'b2b')
            ->reject(fn (array $item): bool => in_array($item['category_slug'] ?? null, $excluded, true))
            ->reject(fn (array $item): bool => in_array((int) ($item['id'] ?? 0), $promoIds, true))
            ->reject(fn (array $item): bool => in_array((int) ($item['id'] ?? 0), $excludedSupplierProductIds, true))
            ->reject(function (array $item) use ($products): bool {
                $product = $products->get((int) ($item['id'] ?? 0));

                return $product && ! $product->onlineOrderDiscountMarginIsSafe((float) ($item['price'] ?? 0));
            })
            ->sum(fn (array $item): float => (float) ($item['price'] ?? 0) * (int) ($item['quantity'] ?? 0)), 2);
    }

    /** Dumping mode: the −3% online discount, switched on and off in the admin (Промокоды), the .env flag by default. */
    public static function onlineDiscountIsPublic(): bool
    {
        return self::onlineDiscountAlwaysPublic() || app(AfterHoursOnline::class)->active();
    }

    public static function onlineDiscountAlwaysPublic(): bool
    {
        return filter_var(
            Setting::get(self::DUMPING_SETTING, config('shop.online_order_discount.public', false) ? '1' : '0'),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    public static function setOnlineDiscount(bool $enabled): void
    {
        Setting::set(self::DUMPING_SETTING, $enabled ? '1' : '0');
    }

    public function codeForRetailCart(?string $code, array $items): ?string
    {
        if ($code || ! app(AfterHoursOnline::class)->active() || $items === []
            || collect($items)->contains(fn (array $item): bool => ($item['pricing_type'] ?? 'retail') === 'b2b')
            || $this->onlineOrderDiscountSubtotal($items) <= 0) {
            return $code;
        }

        return (string) config('shop.online_order_discount.code', 'ONLINE3');
    }

    public function isOnlineOrderDiscountCode(?string $code): bool
    {
        return $this->normalize($code) === $this->normalize(
            (string) config('shop.online_order_discount.code', 'ONLINE3')
        );
    }

    public function onlineOrderDiscountAppliesToPayment(?string $paymentType): bool
    {
        return ! in_array(
            $paymentType,
            (array) config('shop.online_order_discount.excluded_payment_methods', []),
            true
        );
    }

    private function subtotal(array $items): float
    {
        return round(collect($items)->sum(
            fn (array $item): float => (float) ($item['price'] ?? 0) * (int) ($item['quantity'] ?? 0)
        ), 2);
    }
}

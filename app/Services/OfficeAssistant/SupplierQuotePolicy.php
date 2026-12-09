<?php

namespace App\Services\OfficeAssistant;

use App\Models\Supplier;
use App\Models\SupplierMailProfile;
use App\Models\User;
use Carbon\Carbon;

final class SupplierQuotePolicy
{
    /** Neither domain, address, catalogue currency nor an import approval confirms country. */
    public function country(?int $supplierId): array
    {
        $country = SupplierMailProfile::where('supplier_id', $supplierId)->value('settings')['assistant_country'] ?? null;
        if (! is_array($country) || ! Supplier::whereKey($supplierId)->where('is_active', true)->exists()
            || ! in_array($country['classification'] ?? null, ['belarus', 'foreign'], true)
            || empty($country['evidence']) || empty($country['confirmed_at'])
            || ! User::whereKey($country['confirmed_by'] ?? 0)->where('is_active', true)->first()?->isManager()) {
            return ['classification' => 'unknown'];
        }
        try {
            if (Carbon::parse($country['confirmed_at'])->isFuture()) {
                return ['classification' => 'unknown'];
            }
        } catch (\Throwable) {
            return ['classification' => 'unknown'];
        }

        return $country;
    }

    public function request(array $payload): array
    {
        $country = $this->country($payload['supplier_id'] ?? null);
        $by = $country['classification'] === 'belarus';
        $payload['country_evidence'] = $country;
        $payload['currency'] = $by ? 'BYN' : null;
        $payload['price_basis'] = 'final_unit_price';
        $payload['body'] = strtr($payload['body_template'], [
            '{price_question}' => $by ? 'итоговую цену за единицу в BYN' : 'итоговую цену за единицу и явно указать валюту',
            '{price_column}' => $by ? 'цена за единицу в BYN' : 'цена за единицу; валюта',
        ]);

        return $payload;
    }
}

<?php

use App\Models\CrmContactPoint;
use App\Services\Telephony\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ООО «Качественные решения» (official dealer of ООО «ФАЭКС», CRM mail thread 1354): the supplier, its CRM card
 * (requisites from the offer of 27.11.2026, the personal manager Екатерина) and the 14 ФАЭКС collector cabinets
 * ШРН-1…7 / ШРВ-1…7 of database/data/faeks_kollektornye_shkafy_2026_11.json — in stock (more than 50 of each),
 * purchase = price without VAT × 1.2, retail = their recommended price. Photos come from the supplier's archives (public/img/products/faeks).
 */
return new class extends Migration
{
    private const SUPPLIER_CODE = 'kachestvennye-resheniya';

    public function up(): void
    {
        // Other tests count counterparties and contacts: a test database gets this data only when a test asks for it.
        if (! Schema::hasTable('suppliers') || ! Schema::hasTable('crm_counterparties')
            || (app()->runningUnitTests() && ! config('testing.faeks_supplier_migration'))) {
            return;
        }
        $now = now();

        $counterpartyId = DB::table('crm_counterparties')->where('unp', '693329274')->value('id')
            ?? DB::table('crm_counterparties')->where('name', 'like', '%Качественные решения%')->value('id');
        $requisites = [
            'unp' => '693329274',
            'legal_name' => 'ООО «Качественные решения»',
            'legal_address' => '223056, Минский р-н, а.г. Сеница, ул. Армейская, 8, пом. 1',
            'actual_address' => '223056, Минский р-н, а.г. Сеница, ул. Армейская, 8, пом. 1',
            'bank_name' => 'ОАО «БНБ-Банк», г. Минск',
            'bank_bic' => 'BLNBBY2X',
            'bank_iban' => 'BY61BLNB30120000991368000933',
            'website' => 'kr112.by',
        ];
        if (! $counterpartyId) {
            $counterpartyId = DB::table('crm_counterparties')->insertGetId($requisites + [
                'type' => 'organization', 'classification' => 'supplier', 'status' => 'active',
                'name' => 'ООО "Качественные решения"', 'source' => 'mail', 'created_at' => $now, 'updated_at' => $now,
            ]);
        } else {
            $current = (array) DB::table('crm_counterparties')->where('id', $counterpartyId)->first();
            $fill = array_filter($requisites, fn ($value, $key) => blank($current[$key] ?? null), ARRAY_FILTER_USE_BOTH);
            if (in_array($current['classification'] ?? null, [null, '', 'unclassified'], true)) {
                $fill['classification'] = 'supplier';
            }
            if ($fill !== []) {
                DB::table('crm_counterparties')->where('id', $counterpartyId)->update($fill + ['updated_at' => $now]);
            }
        }

        $this->contact((int) $counterpartyId, $now);

        DB::table('suppliers')->updateOrInsert(['code' => self::SUPPLIER_CODE], [
            'crm_counterparty_id' => $counterpartyId,
            'name' => 'ООО «Качественные решения»',
            'currency' => 'BYN',
            'currency_rate' => 1,
            'contact' => 'Екатерина, персональный менеджер: +375 29 122-01-80 (Telegram, Viber); info@kr112.by; тел. +375 17 566-00-10, +375 29 336-71-30; пн–пт 8:30–17:00',
            'notes' => 'Официальный дилер ООО «ФАЭКС» (коллекторные шкафы ШРВ/ШРН). КП от 27.11.2026: цены без НДС, рекомендованная розница с НДС. '
                .'Онлайн-выгрузки остатков нет; складская позиция, более 50–100 шт. каждой; готовы закрепить за нами остаток (например, по 20 шт.). Переписка CRM 1354.',
            'is_active' => true,
            'updated_at' => $now,
            'created_at' => DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('created_at') ?? $now,
        ]);

        if (app()->runningUnitTests()) {
            return;
        }
        Artisan::call('catalog:create-sbg-brand-cards', ['file' => 'database/data/faeks_kollektornye_shkafy_2026_11.json', '--apply' => true]);
    }

    private function contact(int $counterpartyId, $now): void
    {
        if (! Schema::hasTable('crm_contacts')) {
            return;
        }
        $contactId = DB::table('crm_contacts')->where('counterparty_id', $counterpartyId)->where('full_name', 'Екатерина')->value('id')
            ?? DB::table('crm_contacts')->insertGetId([
                'counterparty_id' => $counterpartyId, 'full_name' => 'Екатерина', 'position' => 'Персональный менеджер',
                'is_primary' => true, 'is_active' => true, 'notes' => 'Telegram, Viber. Пн–пт 8:30–17:00.',
                'created_at' => $now, 'updated_at' => $now,
            ]);
        $points = [
            [$contactId, 'phone', '+375 29 122-01-80', 'Мобильный (Telegram, Viber)', true],
            [$contactId, 'email', 'info@kr112.by', 'Почта', true],
            [null, 'phone', '+375 17 566-00-10', 'Офис', false],
            [null, 'phone', '+375 29 336-71-30', 'Офис', false],
        ];
        foreach ($points as [$contact, $type, $value, $label, $primary]) {
            // The model formats and normalizes the value; skip a phone or e-mail the counterparty already has.
            $point = new CrmContactPoint(['contact_id' => $contact, 'counterparty_id' => $counterpartyId, 'type' => $type,
                'value' => $value, 'label' => $label, 'is_primary' => $primary, 'is_active' => true]);
            $normalized = $type === 'phone' ? (PhoneNumber::normalize($value) ?? '') : mb_strtolower($value);
            if (! DB::table('crm_contact_points')->where('counterparty_id', $counterpartyId)->where('normalized_value', $normalized)->exists()) {
                $point->save();
            }
        }
    }

    public function down(): void
    {
        // The supplier, its CRM card and the cards stay: they may already be in orders.
    }
};

<?php

namespace Tests\Feature;

use App\Models\CrmContactPoint;
use App\Models\CrmCounterparty;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LinkSupplierCrmByUnpCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_takes_the_contacts_of_the_counterparty_with_the_same_unp(): void
    {
        $supplier = Supplier::query()->updateOrCreate(['code' => 'rusklimat'], ['name' => 'Русклимат', 'currency' => 'BYN', 'is_active' => true, 'contact' => 'https://rusklimat.by/']);
        $supplier->forceFill(['crm_counterparty_id' => null])->save();
        $counterparty = CrmCounterparty::query()->create(['type' => 'company', 'name' => 'Русклимат-М ООО', 'unp' => '193253672', 'classification' => 'unclassified']);
        CrmContactPoint::query()->create(['counterparty_id' => $counterparty->id, 'type' => 'email', 'value' => 'manager@rusklimat.com', 'normalized_value' => 'manager@rusklimat.com', 'is_active' => true]);

        $this->artisan('supplier:link-crm-by-unp', ['code' => 'rusklimat', 'unp' => '193 253 672'])
            ->expectsOutputToContain('metric.supplier_crm.emails=1')
            ->expectsOutputToContain('audit.supplier_crm.email_domain=rusklimat.com:1')
            ->assertSuccessful();
        $this->assertNull($supplier->fresh()->crm_counterparty_id);

        $this->artisan('supplier:link-crm-by-unp', ['code' => 'rusklimat', 'unp' => '193253672', '--name' => 'ООО «Русклимат-М»', '--apply' => true])
            ->expectsOutputToContain('metric.supplier_crm.linked=1')
            ->assertSuccessful();
        $supplier = $supplier->fresh();
        $this->assertSame([$counterparty->id, 'ООО «Русклимат-М»'], [(int) $supplier->crm_counterparty_id, $supplier->name]);
        $this->assertContains('manager@rusklimat.com', $supplier->contactEmailAddresses());
        $this->assertSame('supplier', $counterparty->fresh()->classification);

        $this->artisan('supplier:link-crm-by-unp', ['code' => 'rusklimat', 'unp' => '100000000'])->assertFailed();
    }
}

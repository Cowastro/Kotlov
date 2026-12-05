<?php

namespace App\Console\Commands;

use App\Models\CrmCounterparty;
use App\Models\Supplier;
use Illuminate\Console\Command;

/**
 * Ties a supplier to its CRM counterparty (imported from 1С) by the exact УНП, so the supplier card and the
 * order requests take the phones and e-mails kept in 1С. The supplier name and site can be set at the same time.
 * Only counts and the e-mail domains are printed: the addresses themselves stay in the admin.
 *
 *   php artisan supplier:link-crm-by-unp rusklimat 193253672                                   # dry run
 *   php artisan supplier:link-crm-by-unp rusklimat 193253672 --name="ООО «Русклимат-М»" --contact=https://b2b.rusklimat.com/ --apply
 */
class LinkSupplierCrmByUnpCommand extends Command
{
    protected $signature = 'supplier:link-crm-by-unp
        {code : Supplier code}
        {unp : УНП of the company}
        {--name= : New supplier name}
        {--contact= : New site or general contact of the supplier}
        {--apply : Save the link}';

    protected $description = 'Link a supplier to the CRM counterparty with the given УНП (phones and e-mails from 1С)';

    public function handle(): int
    {
        $supplier = Supplier::query()->where('code', (string) $this->argument('code'))->first();
        $unp = preg_replace('/\D+/', '', (string) $this->argument('unp'));
        if (! $supplier || strlen((string) $unp) !== 9) {
            $this->error('Нет поставщика или УНП не из 9 цифр.');

            return self::FAILURE;
        }
        $candidates = CrmCounterparty::query()->where('unp', $unp)->with('contactPoints')->get();
        $this->line('metric.supplier_crm.candidates='.$candidates->count());
        if ($candidates->count() !== 1) {
            $this->warn($candidates->isEmpty() ? 'В CRM нет контрагента с этим УНП.' : 'Несколько контрагентов с этим УНП — выберите в админке.');

            return $candidates->isEmpty() ? self::FAILURE : self::SUCCESS;
        }
        $counterparty = $candidates->first();
        $active = $counterparty->contactPoints->where('is_active', true);
        $emails = $active->where('type', 'email');
        $this->line('metric.supplier_crm.counterparty_id='.$counterparty->id);
        $this->line('metric.supplier_crm.emails='.$emails->count());
        $this->line('metric.supplier_crm.phones='.$active->where('type', 'phone')->count());
        foreach ($emails->map(fn ($p) => mb_strtolower((string) substr(strrchr((string) $p->normalized_value, '@') ?: '', 1)))->filter()->countBy() as $domain => $count) {
            $this->line("audit.supplier_crm.email_domain={$domain}:{$count}");
        }
        $this->line('metric.supplier_crm.already_linked='.(int) ((int) $supplier->crm_counterparty_id === (int) $counterparty->id));

        if ($this->option('apply')) {
            $supplier->forceFill(array_filter([
                'crm_counterparty_id' => $counterparty->id,
                'name' => $this->option('name') ?: null,
                'contact' => $this->option('contact') ?: null,
            ]))->save();
            if ($counterparty->classification === 'unclassified') {
                $counterparty->forceFill(['classification' => 'supplier'])->save();
            }
            $this->line('metric.supplier_crm.linked=1');
        }

        return self::SUCCESS;
    }
}

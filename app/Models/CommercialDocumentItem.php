<?php

namespace App\Models;

use App\Services\CommercialDocuments\InvoiceCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommercialDocumentItem extends Model
{
    protected $fillable = [
        'commercial_document_id', 'product_id', 'name', 'sku', 'unit', 'quantity',
        'unit_price', 'discount_percent', 'vat_rate', 'line_total', 'sort_order', 'portal_snapshot',
        'accounting_unit', 'accounting_quantity', 'net_unit_price', 'net_total', 'vat_amount', 'onec_integration_product_id',
    ];

    protected $casts = [
        'quantity' => 'decimal:3',
        'unit_price' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'line_total' => 'decimal:2',
        'portal_snapshot' => 'array',
        'accounting_quantity' => 'decimal:3',
        'net_unit_price' => 'decimal:2',
        'net_total' => 'decimal:2',
        'vat_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::saving(function (CommercialDocumentItem $item): void {
            if ($item->document?->calculation_method === InvoiceCalculator::METHOD) {
                $amounts = app(InvoiceCalculator::class)->line(
                    $item->accounting_quantity, $item->net_unit_price, $item->vat_rate, $item->discount_percent,
                );
                $item->forceFill(collect($amounts)->only(['net_total', 'vat_amount', 'line_total'])->all());

                return;
            }
            $gross = (float) $item->quantity * (float) $item->unit_price;
            $item->line_total = round($gross * (1 - ((float) $item->discount_percent / 100)), 2);
        });

        static::saved(fn (CommercialDocumentItem $item) => $item->document?->recalculate());
        static::deleted(fn (CommercialDocumentItem $item) => $item->document?->recalculate());
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'commercial_document_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

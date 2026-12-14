<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A retail price proposed by a supplier import for a card held for price confirmation (see SupplierRetailPrice). */
class ProductRetailProposal extends Model
{
    public const OPEN = 'open';

    protected $fillable = ['product_id', 'current_price', 'proposed_price', 'supplier_id', 'supplier_product_id', 'basis', 'source', 'state', 'decided_by', 'decided_at'];

    protected $casts = ['current_price' => 'decimal:2', 'proposed_price' => 'decimal:2', 'decided_at' => 'datetime'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}

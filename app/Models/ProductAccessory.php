<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class ProductAccessory extends Model
{
    protected $fillable = ['product_id', 'accessory_product_id', 'kind', 'compatibility_note', 'evidence', 'is_confirmed', 'confirmed_by', 'confirmed_at'];

    protected $casts = ['is_confirmed' => 'boolean', 'confirmed_at' => 'datetime'];

    protected static function booted(): void
    {
        self::saving(function (self $link) {
            if ((int) $link->product_id === (int) $link->accessory_product_id) {
                throw ValidationException::withMessages(['accessory_product_id' => 'Товар не может быть аксессуаром самого себя.']);
            }
            if (! in_array($link->kind, ['option', 'part'], true)) {
                throw ValidationException::withMessages(['kind' => 'Выберите опцию или комплектующую.']);
            }
            if ($link->is_confirmed && (! $link->confirmed_by || ! $link->confirmed_at || ! trim((string) $link->evidence))) {
                throw ValidationException::withMessages(['is_confirmed' => 'Укажите источник и сотрудника, подтвердившего совместимость.']);
            }
            if (! $link->is_confirmed) {
                $link->confirmed_by = null;
                $link->confirmed_at = null;
            }
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function accessory(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'accessory_product_id');
    }
}

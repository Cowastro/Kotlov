<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An installer offered on product cards of one category (and its subcategories) in one city. A paid place is
 * marked «Реклама» on the site; the period limits when it is shown. Events count what each place brings.
 */
class InstallerPlacement extends Model
{
    public const EVENT_IMPRESSION = 'impression';

    public const EVENT_PROFILE = 'profile';

    public const EVENT_REQUEST = 'request';

    protected $fillable = [
        'installer_profile_id', 'city_id', 'category_id', 'is_active', 'is_advertisement',
        'starts_at', 'ends_at', 'sort', 'note',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_advertisement' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function installerProfile(): BelongsTo
    {
        return $this->belongsTo(InstallerProfile::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(InstallerPlacementEvent::class);
    }

    /** Active, inside its period, with a published and active installer profile. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->whereHas('installerProfile', fn (Builder $q) => $q->where('is_published', true)->where('status', 'active'));
    }

    public function record(string $event, ?int $productId = null, ?int $installRequestId = null): void
    {
        $this->events()->create([
            'event' => $event,
            'product_id' => $productId,
            'install_request_id' => $installRequestId,
        ]);
    }
}

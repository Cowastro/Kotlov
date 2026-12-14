<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstallerPlacementEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['installer_placement_id', 'event', 'product_id', 'install_request_id'];

    public function placement(): BelongsTo
    {
        return $this->belongsTo(InstallerPlacement::class, 'installer_placement_id');
    }
}

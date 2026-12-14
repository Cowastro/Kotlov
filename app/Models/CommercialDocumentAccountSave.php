<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CommercialDocumentAccountSave extends Model
{
    protected $fillable = ['user_id', 'commercial_document_id', 'portal_link_id'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(CommercialDocument::class, 'commercial_document_id');
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(CommercialDocumentPortalLink::class, 'portal_link_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceSpecification extends Model
{
    protected $fillable = ['commercial_document_id', 'commercial_contract_id', 'number', 'issued_at', 'snapshot'];

    protected $casts = ['snapshot' => 'array', 'issued_at' => 'date'];
}

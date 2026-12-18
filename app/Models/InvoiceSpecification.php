<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceSpecification extends Model
{
    protected $fillable = ['commercial_document_id', 'commercial_contract_id', 'number', 'issued_at', 'snapshot'];

    public function pdfName(): string
    {
        return 'Спецификация-'.$this->number.'-к-'.$this->snapshot['contract'].'.pdf';
    }

    protected $casts = ['snapshot' => 'array', 'issued_at' => 'date'];
}

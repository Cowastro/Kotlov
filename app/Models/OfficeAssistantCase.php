<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OfficeAssistantCase extends Model
{
    protected $guarded = [];

    protected $hidden = ['payload'];

    protected $casts = ['payload' => 'encrypted:array', 'claimed_at' => 'datetime', 'next_control_at' => 'datetime', 'telegram_attempted_at' => 'datetime', 'telegram_sent_at' => 'datetime'];

    public function thread()
    {
        return $this->belongsTo(CrmMailThread::class, 'mail_thread_id');
    }

    public function drafts()
    {
        return $this->hasMany(OfficeAssistantDraft::class, 'case_id');
    }

    public function reviewReason(): string
    {
        return match ($this->last_error) {
            'description_requires_review' => 'Уточните исходные данные по вопросам ниже. Запрос поставщику не подготовлен.',
            'description_product_confirmation_required' => 'Менеджеру нужно проверить предложенную модель, артикул и пригодность для условий клиента. Счёт автоматически не готовится.',
            'sku_missing_or_ambiguous' => 'Артикул не найден или связан с несколькими товарами. Нужна проверка точной модели.',
            'exact_sku_and_quantity_required','line_format_requires_review' => 'Не удалось однозначно определить артикул и количество каждой позиции. Количество 1 не подставляется.',
            'approved_supplier_required','supplier_recipient_requires_review' => 'Нужно проверить поставщика и точный адрес запроса.',
            'message_type_requires_review' => 'Нужно определить тип письма: прайс или остатки не обрабатываются как заказ.',
            'supplier_confirmation_requires_review' => 'Поставщик подтвердил не все условия. Проверьте указанные ниже позиции.',
            'attachment_format_requires_review','pdf_text_requires_review' => 'Вложение требует ручного разбора: DOC, скан или неподдерживаемый формат.',
            default => 'Нужно вручную проверить исходные данные. Ничего не подтверждено и не отправлено автоматически.',
        };
    }
}

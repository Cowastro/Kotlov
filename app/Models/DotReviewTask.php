<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class DotReviewTask extends Model
{
    public const TYPES = ['customer_message' => 'Новое письмо клиента', 'supplier_reply' => 'Ответ поставщика', 'manual_review' => 'Ручной разбор'];

    public const SIGNALS = ['pending' => 'Сигнал ожидает отправки', 'accepted' => 'Telegram принял сигнал',
        'failed' => 'Telegram отклонил сигнал', 'uncertain' => 'Доставка сигнала не подтверждена', 'sending' => 'Проверяем доставку сигнала'];

    protected $guarded = [];

    protected $hidden = ['result'];

    protected $casts = ['result' => 'encrypted:array', 'signal_attempted_at' => 'datetime',
        'signal_sent_at' => 'datetime', 'opened_at' => 'datetime', 'ready_at' => 'datetime'];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(CrmMailThread::class, 'thread_id');
    }

    public function sourceThread(): BelongsTo
    {
        return $this->belongsTo(CrmMailThread::class, 'source_thread_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(CrmMailMessage::class, 'message_id');
    }

    public function code(): string
    {
        return 'DOT-'.$this->id;
    }

    public function cardUrl(): string
    {
        return url('/admin/crm-mail-threads/'.$this->thread_id).'?dot_task='.$this->id;
    }

    public function label(): string
    {
        return $this->state === 'ready' ? 'Рекомендация сохранена' : 'Ожидает разбора — результат ещё не сохранён';
    }
}

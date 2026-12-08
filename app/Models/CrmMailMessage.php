<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CrmMailMessage extends Model
{
    protected $fillable = [
        'thread_id', 'mailbox_id', 'sent_by_user_id', 'message_id', 'in_reply_to',
        'imap_uid', 'direction', 'from_name', 'from_email', 'to', 'cc', 'subject',
        'text_body', 'html_body', 'attachments_count', 'is_read', 'received_at',
        'sent_at', 'metadata',
    ];

    protected $casts = [
        'to' => 'array',
        'cc' => 'array',
        'metadata' => 'array',
        'is_read' => 'boolean',
        'received_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(CrmMailThread::class, 'thread_id');
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(CrmMailbox::class, 'mailbox_id');
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function readers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'crm_mail_message_reads', 'message_id', 'user_id')
            ->withPivot('opened_at')
            ->orderByPivot('opened_at');
    }

    public function scopeUnreadFor(Builder $query, ?int $userId): Builder
    {
        return $query->where('crm_mail_messages.direction', 'incoming')
            ->where('crm_mail_messages.is_read', false)
            ->when($userId !== null, fn (Builder $query): Builder => $query
                ->whereNotExists(self::readReceiptQuery($userId)));
    }

    public static function readReceiptQuery(int $userId): QueryBuilder
    {
        return (new static)->getConnection()->table('crm_mail_message_reads')
            ->selectRaw('1')
            ->whereColumn('crm_mail_message_reads.message_id', 'crm_mail_messages.id')
            ->where('crm_mail_message_reads.user_id', $userId);
    }

    public function isLatestInThread(): bool
    {
        $latestId = static::query()
            ->where('thread_id', $this->thread_id)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->value('id');

        return (int) $latestId === (int) $this->id;
    }

    /** Mail of the mailboxes the employee may see (see CrmMailbox::scopeVisibleTo). */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user?->isAdmin()) {
            return $query;
        }

        return $query->where(fn (Builder $query): Builder => $query
            ->whereNull($query->qualifyColumn('mailbox_id'))
            ->orWhereIn($query->qualifyColumn('mailbox_id'), CrmMailbox::query()->visibleTo($user)->select('id')));
    }
}

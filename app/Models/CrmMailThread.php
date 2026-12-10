<?php

namespace App\Models;

use App\Services\CommercialDocuments\CommercialDocumentMailSync;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CrmMailThread extends Model
{
    use SoftDeletes;

    public const AUTOMATIC_SPAM_THREAD_PREFIX = 'auto-spam:';

    public const STATUSES = [
        'draft' => 'Черновик',
        'new' => 'Новый лид',
        'in_progress' => 'В работе',
        'waiting_customer' => 'Ждём клиента',
        'waiting_manager' => 'Нужен ответ',
        'closed' => 'Закрыто',
        'spam' => 'Спам',
    ];

    /** Classifier categories that are not a customer request: offers of services, price lists, bulk mail. */
    public const NOT_CLIENT_REQUEST_CATEGORIES = ['marketing', 'cooperation', 'supplier_price', 'supplier_reply', 'service'];

    /**
     * Service offers the classifier does not mark (it may also be off): a company speaking of its own
     * services in the first person plural. Filter-only, read-only; stems skip the first letter because
     * SQLite LIKE ignores case only for ASCII. Customers write «оказываете / предлагаете», not «-ем».
     */
    public const SERVICE_OFFER_PATTERNS = ['%редоставляем%слуг%', '%казываем%слуг%', '%редлагаем%слуг%'];

    /**
     * Where a letter's own text ends and the quoted history begins: the line rules of
     * OfficeAssistant\CurrentMailText, so the offer heuristic reads only what this sender wrote now.
     */
    public const QUOTE_MARKERS = ['
>', '-----Original', '-----Исходное', '-----Пересылаемое', '-----Пересланное',
        '
From:', '
От:', '
Отправлено:', '
Sent:', '
Кому:', '
To:', 'wrote:', 'писал:', 'писала:', 'писали:', 'писал(а):'];

    /** A subject with these prefixes is inherited from the thread, not written by the sender now. */
    public const REPLY_SUBJECT_PREFIXES = ['Re:', 'RE:', 're:', 'Re[', 'Fwd:', 'FWD:', 'Fw:', 'FW:', 'AW:', 'Aw:', 'Ответ:', 'ОТВЕТ:', 'Отв:'];

    public const PRIORITIES = [
        'low' => 'Низкий',
        'normal' => 'Обычный',
        'high' => 'Высокий',
        'urgent' => 'Срочно',
    ];

    public const SALES_STAGES = [
        'new_inquiry' => 'Новый запрос',
        'qualification' => 'Уточнение потребности',
        'proposal_sent' => 'КП отправлено',
        'contact_planned' => 'Запланирован контакт',
        'decision_pending' => 'Клиент думает',
        'negotiation' => 'Переговоры / дожим',
        'needs_revision' => 'Нужна корректировка КП',
        'won' => 'Сделка успешна',
        'lost' => 'Сделка не состоялась',
    ];

    public const OPEN_SALES_STAGES = [
        'new_inquiry',
        'qualification',
        'proposal_sent',
        'contact_planned',
        'decision_pending',
        'negotiation',
        'needs_revision',
    ];

    protected $fillable = [
        'mailbox_id', 'crm_counterparty_id', 'crm_contact_id', 'assigned_user_id', 'order_id',
        'supplier_order_request_id', 'product_id', 'supplier_id',
        'thread_key', 'subject', 'participant_name', 'participant_email', 'status', 'sales_stage',
        'priority', 'messages_count', 'unread_count', 'last_message_at', 'handled_at',
        'next_follow_up_at', 'follow_up_note', 'manager_note', 'source_thread_id',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'handled_at' => 'datetime',
        'next_follow_up_at' => 'datetime',
        'reply_waiting_since' => 'datetime',
        'client_last_incoming_at' => 'datetime',
        'reply_unconfirmed_at' => 'datetime',
        'reply_delivery_failed_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    public function mailAssessments(): HasMany
    {
        return $this->hasMany(CrmMailAssessment::class, 'thread_id');
    }

    protected static function booted(): void
    {
        static::forceDeleting(function (CrmMailThread $thread): void {
            if ($thread->status === 'spam' && ! $thread->isAutomaticSpamThread()) {
                static::rememberBlockedSender($thread->mailbox_id, $thread->participant_email);
            }

            if (Schema::hasTable('crm_mail_deleted_messages')) {
                $now = now();
                $markers = $thread->messages()
                    ->whereNotNull('imap_uid')
                    ->get(['mailbox_id', 'imap_uid', 'message_id'])
                    ->map(fn (CrmMailMessage $message): array => [
                        'mailbox_id' => $message->mailbox_id,
                        'imap_uid' => $message->imap_uid,
                        'message_id' => $message->message_id,
                        'deleted_at' => $now,
                    ])
                    ->all();

                if ($markers !== []) {
                    DB::table('crm_mail_deleted_messages')->upsert(
                        $markers,
                        ['mailbox_id', 'imap_uid'],
                        ['message_id', 'deleted_at'],
                    );
                }
            }
        });

        static::saved(function (CrmMailThread $thread): void {
            if ($thread->wasChanged([
                'assigned_user_id', 'status', 'sales_stage', 'next_follow_up_at',
                'follow_up_note', 'manager_note',
            ])) {
                app(CommercialDocumentMailSync::class)->fromMailThread($thread);
            }
        });
    }

    public function mailbox(): BelongsTo
    {
        return $this->belongsTo(CrmMailbox::class, 'mailbox_id');
    }

    public function sourceThread(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_thread_id');
    }

    public function splitRequests(): HasMany
    {
        return $this->hasMany(self::class, 'source_thread_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(CrmCounterparty::class, 'crm_counterparty_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(CrmContact::class, 'crm_contact_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function supplierOrderRequest(): BelongsTo
    {
        return $this->belongsTo(SupplierOrderRequest::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(CrmMailMessage::class, 'thread_id')->orderBy('received_at');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(CrmMailMessage::class, 'thread_id')->latestOfMany();
    }

    public function scopeWithPersonalUnreadCount(Builder $query, ?int $userId): Builder
    {
        return $query->withCount(['messages as personal_unread_count' => fn (Builder $messages): Builder => $messages
            ->unreadFor($userId)]);
    }

    /**
     * @param  list<int>  $displayedMessageIds
     * @return list<int>
     */
    public function recordOpenedMessages(int $userId, array $displayedMessageIds): array
    {
        if ($displayedMessageIds === []) {
            return [];
        }

        $messages = $this->messages()->reorder()
            ->whereKey($displayedMessageIds)
            ->where('direction', 'incoming')
            ->whereNotExists(CrmMailMessage::readReceiptQuery($userId))
            ->orderBy('id')
            ->get(['id', 'is_read']);

        $openedAt = now();
        foreach ($messages->chunk(500) as $chunk) {
            DB::table('crm_mail_message_reads')->insertOrIgnore($chunk->map(fn (CrmMailMessage $message): array => [
                'message_id' => $message->id,
                'user_id' => $userId,
                'opened_at' => $openedAt,
            ])->all());
        }

        return $messages->where('is_read', false)->values()->modelKeys();
    }

    public function refreshMessageSummary(): void
    {
        $latestMessage = $this->messages()
            ->reorder()
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();

        $this->forceFill([
            'subject' => $latestMessage?->subject ?: $this->subject,
            'messages_count' => $this->messages()->count(),
            'unread_count' => $this->messages()
                ->where('direction', 'incoming')
                ->where('is_read', false)
                ->count(),
            'last_message_at' => $latestMessage?->received_at ?: $this->last_message_at,
        ])->save();
    }

    public function commercialDocuments(): HasMany
    {
        return $this->hasMany(CommercialDocument::class, 'crm_mail_thread_id');
    }

    public function hasValidRecipient(): bool
    {
        if (filter_var(trim((string) $this->participant_email), FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }

        $draft = $this->relationLoaded('messages')
            ? $this->messages->where('direction', 'draft')->sortByDesc('id')->first()
            : $this->messages()->where('direction', 'draft')->latest('id')->first();

        return collect($draft?->to ?? [])->contains(
            fn (mixed $recipient): bool => is_array($recipient)
                && filter_var(trim((string) ($recipient['email'] ?? '')), FILTER_VALIDATE_EMAIL) !== false,
        );
    }

    public function scopeNeedsAttention(Builder $query): Builder
    {
        return $query->whereIn('status', ['new', 'waiting_manager']);
    }

    public function scopeRequiresReaction(Builder $query): Builder
    {
        return $query->where(function (Builder $reaction): void {
            $reaction->needsAttention()->orWhere(fn (Builder $followUp): Builder => $followUp->followUpDue());
        });
    }

    public function scopeAwaitingReply(Builder $query): Builder
    {
        $latestDirection = CrmMailMessage::query()->select('direction')
            ->whereColumn('thread_id', 'crm_mail_threads.id')
            ->whereIn('direction', ['incoming', 'outgoing'])
            ->orderByRaw('COALESCE(received_at, sent_at, created_at) DESC')
            ->orderByDesc('id')->limit(1);

        return $query->whereNotIn('status', ['closed', 'spam', 'draft'])
            ->where(fn (Builder $stages): Builder => $stages->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['lost', 'won']))
            ->where($latestDirection, 'incoming');
    }

    public function scopeWithReplyWaitingSince(Builder $query): Builder
    {
        $incomingTime = 'COALESCE(waiting_mail.received_at, waiting_mail.sent_at, waiting_mail.created_at)';
        $outgoingTime = 'COALESCE(answer_mail.received_at, answer_mail.sent_at, answer_mail.created_at)';
        $firstUnanswered = DB::table('crm_mail_messages as waiting_mail')
            ->selectRaw($incomingTime)
            ->whereColumn('waiting_mail.thread_id', 'crm_mail_threads.id')
            ->where('waiting_mail.direction', 'incoming')
            ->whereNotExists(fn ($answers) => $answers->selectRaw('1')
                ->from('crm_mail_messages as answer_mail')
                ->whereColumn('answer_mail.thread_id', 'waiting_mail.thread_id')
                ->where('answer_mail.direction', 'outgoing')
                ->whereRaw("($outgoingTime > $incomingTime OR ($outgoingTime = $incomingTime AND answer_mail.id > waiting_mail.id))"))
            ->orderByRaw($incomingTime.' ASC')->orderBy('waiting_mail.id')->limit(1);

        if ($query->getQuery()->columns === null) {
            $query->select('crm_mail_threads.*');
        }

        return $query->addSelect(['reply_waiting_since' => $firstUnanswered]);
    }

    /** Thread states the customer queue never shows (reason tokens of the report: spam, closed, draft). */
    public const CLIENT_EXCLUDED_STATUSES = ['closed', 'spam', 'draft'];

    public const CLIENT_EXCLUDED_STAGES = ['lost', 'won'];

    /** Marketplace whose order mail is not a customer request here. */
    public const MARKETPLACE_MAIL_DOMAIN = '21vek.by';

    /**
     * Senders of delivery status notifications (RFC 3464 / RFC 5321 reserved mailboxes). Their letters
     * are not customer letters; the sender address is stored by the sync, subjects decide nothing.
     */
    public const DELIVERY_NOTICE_SENDERS = ['mailer-daemon@%', 'postmaster@%'];

    /**
     * Steps an incoming letter passes to count as a customer request still waiting for an answer,
     * in the order the report names the first one that removes the last letter (see clientIncoming).
     */
    public const CLIENT_INCOMING_STEPS = [
        'incoming' => 'no_incoming_in_window',
        'not_marketplace' => '21vek',
        'not_delivery_notice' => 'delivery_notice',
        'not_auto_reply' => 'auto_reply',
        'not_classified' => 'classifier',
        'not_service_offer' => 'service_offer',
        'unanswered' => 'answered_to_client',
    ];

    /**
     * Customer threads whose latest meaningful incoming letter has no answer to the customer yet.
     * Meaning comes from the existing mail classifier (crm_mail_assessments); a letter to a
     * supplier, an internal draft or a letter without recipients is not an answer.
     * Read-only: nothing here writes to CRM.
     */
    public function scopeClientAwaitingReply(Builder $query, ?CarbonInterface $lastIncomingSince = null): Builder
    {
        return $query->clientThreadEligible()->whereExists(self::clientIncoming('unanswered', $lastIncomingSince));
    }

    /** Thread-level conditions of the customer queue; clientThreadExclusion() names the one that fails. */
    public function scopeClientThreadEligible(Builder $query): Builder
    {
        return $query->whereNotIn('crm_mail_threads.status', self::CLIENT_EXCLUDED_STATUSES)
            ->where(fn (Builder $stages): Builder => $stages->whereNull('crm_mail_threads.sales_stage')->orWhereNotIn('crm_mail_threads.sales_stage', self::CLIENT_EXCLUDED_STAGES))
            ->whereNull('crm_mail_threads.supplier_id')
            ->whereNull('crm_mail_threads.supplier_order_request_id')
            ->whereRaw(...self::notMarketplaceEmailSql('crm_mail_threads.participant_email'));
    }

    /**
     * An address at the marketplace domain or one of its subdomains, case-insensitive: a foreign
     * domain that merely ends in "21vek.by" (my21vek.by, shop.not21vek.by) is not the marketplace.
     */
    public static function isMarketplaceEmail(?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));

        return str_ends_with($email, '@'.self::MARKETPLACE_MAIL_DOMAIN) || str_ends_with($email, '.'.self::MARKETPLACE_MAIL_DOMAIN);
    }

    /**
     * SQL twin of isMarketplaceEmail() for whereRaw: the column is not the marketplace (NULL passes).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function notMarketplaceEmailSql(string $column): array
    {
        $email = "LOWER(TRIM(COALESCE($column, '')))";

        return ["$email NOT LIKE ? AND $email NOT LIKE ?", ['%@'.self::MARKETPLACE_MAIL_DOMAIN, '%.'.self::MARKETPLACE_MAIL_DOMAIN]];
    }

    /** Report token of the thread-level condition this thread fails, null when it passes all of them. */
    public function clientThreadExclusion(): ?string
    {
        return match (true) {
            in_array($this->status, self::CLIENT_EXCLUDED_STATUSES, true) => $this->status,
            in_array($this->sales_stage, self::CLIENT_EXCLUDED_STAGES, true) => 'won_lost',
            $this->supplier_id !== null || $this->supplier_order_request_id !== null => 'supplier',
            self::isMarketplaceEmail($this->participant_email) => '21vek',
            default => null,
        };
    }

    /** Adds reply_waiting_since (first unanswered customer letter) and client_last_incoming_at. */
    public function scopeWithClientReplyWaiting(Builder $query): Builder
    {
        if ($query->getQuery()->columns === null) {
            $query->select('crm_mail_threads.*');
        }
        $time = self::mailTime('waiting_mail');

        $waitingSince = self::clientIncoming('unanswered', null, 'MIN('.$time.')');
        $grammar = DB::connection()->getQueryGrammar();
        $noRecipients = fn (string $column): string => '('.$grammar->wrap($column).' IS NULL OR LOWER('.$grammar->wrap($column).") IN ('[]', 'null'))";
        $unconfirmed = DB::table('crm_mail_messages as blind_mail')
            ->selectRaw('MAX('.self::mailTime('blind_mail').')')
            ->whereColumn('blind_mail.thread_id', 'crm_mail_threads.id')
            ->where('blind_mail.direction', 'outgoing')
            ->whereRaw($noRecipients('blind_mail.to').' AND '.$noRecipients('blind_mail.cc'))
            ->whereRaw(self::mailTime('blind_mail').' >= ('.$waitingSince->toSql().')', $waitingSince->getBindings());

        // Our letter after the customer wrote came back undelivered: the customer may not have the answer.
        $deliveryFailed = self::whereDeliveryNotice(DB::table('crm_mail_messages as failed_mail')
            ->selectRaw('MAX('.self::mailTime('failed_mail').')')
            ->join('crm_mail_messages as bounced_mail', fn ($link) => $link
                ->on('bounced_mail.message_id', '=', 'failed_mail.in_reply_to')
                ->on('bounced_mail.thread_id', '=', 'failed_mail.thread_id'))
            ->whereColumn('failed_mail.thread_id', 'crm_mail_threads.id')
            ->where('failed_mail.direction', 'incoming')
            ->where('bounced_mail.direction', 'outgoing'), 'failed_mail')
            ->whereRaw(self::mailTime('bounced_mail').' >= ('.$waitingSince->toSql().')', $waitingSince->getBindings());

        return $query->addSelect([
            'reply_waiting_since' => $waitingSince,
            'reply_delivery_failed_at' => $deliveryFailed,
            'client_last_incoming_at' => self::clientIncoming('unanswered', null, 'MAX('.$time.')'),
            // An outgoing letter without recipients after the customer wrote: maybe answered, check by hand.
            'reply_unconfirmed_at' => $unconfirmed,
        ]);
    }

    /** Start of yesterday in Minsk: the «Сегодня и вчера» preset of the customer queue. */
    public static function clientWaitingRecentSince(): CarbonInterface
    {
        return now('Europe/Minsk')->subDay()->startOfDay();
    }

    /**
     * Incoming letters of the thread (correlated to crm_mail_threads.id) that pass the steps of
     * CLIENT_INCOMING_STEPS up to and including $throughStep. The queue uses every step; the report
     * applies them one by one to name the step that removes the last letter.
     */
    public static function clientIncoming(string $throughStep = 'unanswered', ?CarbonInterface $since = null, string $select = '1'): QueryBuilder
    {
        $steps = array_keys(self::CLIENT_INCOMING_STEPS);
        $through = array_search($throughStep, $steps, true);
        if ($through === false) {
            throw new \InvalidArgumentException('Unknown step '.$throughStep);
        }
        $applies = fn (string $step): bool => array_search($step, $steps, true) <= $through;
        $incomingTime = self::mailTime('waiting_mail');

        $query = DB::table('crm_mail_messages as waiting_mail')
            ->selectRaw($select)
            ->whereColumn('waiting_mail.thread_id', 'crm_mail_threads.id')
            ->where('waiting_mail.direction', 'incoming')
            ->when($since, fn ($window) => $window->whereRaw($incomingTime.' >= ?', [$since->copy()->utc()->toDateTimeString()]));

        if ($applies('not_marketplace')) {
            $query->whereRaw(...self::notMarketplaceEmailSql('waiting_mail.from_email'));
        }
        if ($applies('not_delivery_notice')) {
            $query->whereNot(fn ($notice) => self::whereDeliveryNotice($notice, 'waiting_mail'));
        }
        if ($applies('not_auto_reply')) {
            // Flag stored by the IMAP sync from Auto-Submitted / X-Autoreply; older rows have none.
            $flag = DB::connection()->getDriverName() === 'sqlite'
                ? "json_extract(waiting_mail.metadata, '$.auto_reply')"
                : "JSON_UNQUOTE(JSON_EXTRACT(waiting_mail.metadata, '$.auto_reply'))";
            $query->whereRaw("COALESCE($flag, '') <> 'yes'");
        }
        if ($applies('not_classified')) {
            $query->whereNotExists(fn ($assessments) => $assessments->selectRaw('1')
                ->from('crm_mail_assessments as meaning')
                ->whereColumn('meaning.message_id', 'waiting_mail.id')
                ->whereIn('meaning.category', self::NOT_CLIENT_REQUEST_CATEGORIES));
        }
        if ($applies('not_service_offer')) {
            [$ownText, $ownBindings] = self::ownTextSql('waiting_mail.text_body');
            $query->where(fn ($offer) => $offer
                // A definite classification of this very letter decides; «unclear» is no decision.
                ->whereExists(fn ($meaning) => $meaning->selectRaw('1')
                    ->from('crm_mail_assessments as letter_meaning')
                    ->whereColumn('letter_meaning.message_id', 'waiting_mail.id')
                    ->whereNotIn('letter_meaning.category', [...self::NOT_CLIENT_REQUEST_CATEGORIES, 'unclear']))
                ->orWhere(function ($heuristic) use ($ownText, $ownBindings): void {
                    $heuristic->where(function ($subject): void {
                        foreach (self::REPLY_SUBJECT_PREFIXES as $prefix) {
                            $subject->orWhereRaw("TRIM(COALESCE(waiting_mail.subject, '')) LIKE ?", [$prefix.'%']);
                        }
                        $subject->orWhere(function ($own): void {
                            foreach (self::SERVICE_OFFER_PATTERNS as $pattern) {
                                $own->whereRaw("COALESCE(waiting_mail.subject, '') NOT LIKE ?", [$pattern]);
                            }
                        });
                    });
                    foreach (self::SERVICE_OFFER_PATTERNS as $pattern) {
                        $heuristic->whereRaw("$ownText NOT LIKE ?", [...$ownBindings, $pattern]);
                    }
                }));
        }
        if ($applies('unanswered')) {
            $answerTime = self::mailTime('answer_mail');
            $quoted = fn (string $column): string => DB::connection()->getDriverName() === 'sqlite'
                ? "'%\"' || LOWER($column) || '\"%'"
                : "CONCAT('%\"', LOWER($column), '\"%')";
            $to = DB::connection()->getQueryGrammar()->wrap('answer_mail.to');
            $cc = DB::connection()->getQueryGrammar()->wrap('answer_mail.cc');
            $query->whereNotExists(fn ($answers) => $answers->selectRaw('1')
                ->from('crm_mail_messages as answer_mail')
                ->whereColumn('answer_mail.thread_id', 'waiting_mail.thread_id')
                ->where('answer_mail.direction', 'outgoing')
                ->whereRaw("($answerTime > $incomingTime OR ($answerTime = $incomingTime AND answer_mail.id > waiting_mail.id))")
                // Only a letter provably addressed to the customer is a reply. One without recipients
                // proves nothing: the thread stays and is marked for checking (reply_unconfirmed_at).
                ->where(fn ($customer) => $customer
                    ->whereRaw("LOWER($to) LIKE ".$quoted('waiting_mail.from_email'))
                    ->orWhereRaw("LOWER($cc) LIKE ".$quoted('waiting_mail.from_email'))
                    ->orWhereRaw("LOWER($to) LIKE ".$quoted('crm_mail_threads.participant_email')))
                // A letter that came back undelivered is no reply (reply_delivery_failed_at marks it).
                ->whereNotExists(fn ($failed) => self::bouncesOf($failed, 'answer_mail')));
        }

        return $query;
    }

    /** Delivery notices that reply exactly to the outgoing letter $outgoing (In-Reply-To = its Message-ID). */
    private static function bouncesOf($query, string $outgoing)
    {
        return self::whereDeliveryNotice($query->selectRaw('1')
            ->from('crm_mail_messages as failed_mail')
            ->whereColumn('failed_mail.thread_id', $outgoing.'.thread_id')
            ->where('failed_mail.direction', 'incoming')
            ->whereNotNull($outgoing.'.message_id')
            ->whereColumn('failed_mail.in_reply_to', $outgoing.'.message_id'), 'failed_mail');
    }

    private static function whereDeliveryNotice($query, string $alias)
    {
        return $query->where(function ($senders) use ($alias): void {
            foreach (self::DELIVERY_NOTICE_SENDERS as $pattern) {
                $senders->orWhereRaw("LOWER(COALESCE($alias.from_email, '')) LIKE ?", [$pattern]);
            }
        });
    }

    /**
     * SQL for the first 500 characters of a letter's own text: everything before the earliest quote
     * marker (QUOTE_MARKERS). A newline is put in front so a letter that starts with «>» is all quote.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function ownTextSql(string $column): array
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $text = $sqlite ? "(char(10) || COALESCE($column, ''))" : "CONCAT(CHAR(10 USING utf8mb4), COALESCE($column, ''))";
        $positions = [];
        $bindings = [];
        foreach (self::QUOTE_MARKERS as $marker) {
            $positions[] = "CASE WHEN INSTR($text, ?) > 0 THEN INSTR($text, ?) ELSE 100000 END";
            array_push($bindings, $marker, $marker);
        }
        $cut = ($sqlite ? 'MIN(' : 'LEAST(').implode(', ', $positions).', 502)';

        return ["SUBSTR($text, 1, $cut - 1)", $bindings];
    }

    private static function mailTime(string $alias): string
    {
        return "COALESCE($alias.received_at, $alias.sent_at, $alias.created_at)";
    }

    public function replyWaitingMinutes(): ?int
    {
        return $this->reply_waiting_since
            ? max(0, (int) floor((now()->timestamp - $this->reply_waiting_since->timestamp) / 60))
            : null;
    }

    public function replyWaitingLabel(): ?string
    {
        $minutes = $this->replyWaitingMinutes();
        if ($minutes === null) {
            return null;
        }

        return 'Ждёт '.match (true) {
            $minutes < 1 => '<1 мин',
            $minutes < 60 => $minutes.' мин',
            $minutes < 1440 => intdiv($minutes, 60).' ч'.($minutes % 60 ? ' '.($minutes % 60).' мин' : ''),
            default => intdiv($minutes, 1440).' д'.(intdiv($minutes % 1440, 60) ? ' '.intdiv($minutes % 1440, 60).' ч' : ''),
        };
    }

    public function scopePotentialDeals(Builder $query): Builder
    {
        return $query
            ->where('status', '!=', 'closed')
            ->whereIn('sales_stage', self::OPEN_SALES_STAGES);
    }

    public function scopeFollowUpDue(Builder $query): Builder
    {
        return $query
            ->whereNotIn('status', ['draft', 'closed', 'spam'])
            ->whereNotNull('next_follow_up_at')
            ->where('next_follow_up_at', '<=', now());
    }

    public function hasDueFollowUp(): bool
    {
        return ! in_array($this->status, ['draft', 'closed', 'spam'], true)
            && $this->next_follow_up_at?->lessThanOrEqualTo(now()) === true;
    }

    public function scopeAssignedWork(Builder $query, int $userId): Builder
    {
        return $query->where('assigned_user_id', $userId)
            ->whereNotIn('status', ['draft', 'closed', 'spam']);
    }

    public function scopeLatestMessageDirection(Builder $query, string $direction): Builder
    {
        return $query->whereHas(
            'latestMessage',
            fn (Builder $messages): Builder => $messages->where('direction', $direction),
        );
    }

    public function isPotentialDeal(): bool
    {
        return in_array($this->sales_stage, self::OPEN_SALES_STAGES, true);
    }

    public function markProposalSent(?int $userId = null): void
    {
        $this->forceFill([
            'assigned_user_id' => $this->assigned_user_id ?: $userId,
            'sales_stage' => 'proposal_sent',
            'status' => 'waiting_customer',
            'next_follow_up_at' => now()->addWeekdays(2)->setTime(10, 0),
            'follow_up_note' => 'Связаться с клиентом после отправки коммерческого предложения.',
        ])->save();
    }

    public function markCustomerReplied(): void
    {
        if ($this->status === 'spam') {
            return;
        }

        $updates = [
            'status' => $this->status === 'new' ? 'new' : 'waiting_manager',
        ];

        if (! $this->isPotentialDeal()) {
            $this->forceFill($updates)->save();

            return;
        }

        $this->forceFill($updates + [
            'sales_stage' => 'negotiation',
            'next_follow_up_at' => now(),
            'follow_up_note' => 'Получен ответ клиента — обработать и назначить следующий контакт.',
        ])->save();
    }

    public function takeFor(int $userId, bool $recordClaim = false): void
    {
        DB::transaction(function () use ($userId, $recordClaim): void {
            $this->forceFill([
                'assigned_user_id' => $userId,
                'status' => 'in_progress',
            ])->save();

            if ($recordClaim) {
                DB::table('crm_mail_thread_claims')->insert([
                    'thread_id' => $this->id,
                    'user_id' => $userId,
                    'claimed_at' => now(),
                ]);
            }

            $this->counterparty()
                ->whereNull('responsible_user_id')
                ->update(['responsible_user_id' => $userId]);
        });
    }

    public function markAsSpam(): void
    {
        DB::transaction(function (): void {
            static::rememberBlockedSender($this->mailbox_id, $this->participant_email);

            $threads = static::query()
                ->where('mailbox_id', $this->mailbox_id)
                ->where('participant_email', mb_strtolower(trim((string) $this->participant_email)));
            $threadIds = (clone $threads)->pluck('id');

            $threads->update([
                'status' => 'spam',
                'unread_count' => 0,
                'handled_at' => now(),
                'updated_at' => now(),
            ]);

            CrmMailMessage::query()
                ->whereIn('thread_id', $threadIds)
                ->where('direction', 'incoming')
                ->update(['is_read' => true]);
        });

        $this->refresh();
    }

    public function restoreFromSpam(): void
    {
        if ($this->isAutomaticSpamThread() && ! static::senderIsBlocked($this->mailbox_id, $this->participant_email)) {
            $this->forceFill(['status' => 'waiting_manager', 'handled_at' => null])->save();

            return;
        }

        if (Schema::hasTable('crm_mail_blocked_senders')) {
            DB::table('crm_mail_blocked_senders')
                ->where('mailbox_id', $this->mailbox_id)
                ->where('email', mb_strtolower(trim((string) $this->participant_email)))
                ->delete();
        }

        static::query()
            ->where('mailbox_id', $this->mailbox_id)
            ->where('participant_email', mb_strtolower(trim((string) $this->participant_email)))
            ->where('status', 'spam')
            ->update([
                'status' => 'waiting_manager',
                'handled_at' => null,
                'updated_at' => now(),
            ]);

        $this->refresh();
    }

    public static function senderIsBlocked(int $mailboxId, string $email): bool
    {
        $email = mb_strtolower(trim($email));

        if (Schema::hasTable('crm_mail_blocked_senders')
            && DB::table('crm_mail_blocked_senders')
                ->where('mailbox_id', $mailboxId)
                ->where('email', $email)
                ->exists()) {
            return true;
        }

        return static::query()
            ->where('mailbox_id', $mailboxId)
            ->where('participant_email', $email)
            ->where('status', 'spam')
            ->where('thread_key', 'not like', self::AUTOMATIC_SPAM_THREAD_PREFIX.'%')
            ->exists();
    }

    private function isAutomaticSpamThread(): bool
    {
        return str_starts_with($this->thread_key, self::AUTOMATIC_SPAM_THREAD_PREFIX);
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

    private static function rememberBlockedSender(int $mailboxId, ?string $email): void
    {
        $email = mb_strtolower(trim((string) $email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)
            || ! Schema::hasTable('crm_mail_blocked_senders')) {
            return;
        }

        DB::table('crm_mail_blocked_senders')->upsert(
            [[
                'mailbox_id' => $mailboxId,
                'email' => $email,
                'blocked_at' => now(),
            ]],
            ['mailbox_id', 'email'],
            ['blocked_at'],
        );
    }
}

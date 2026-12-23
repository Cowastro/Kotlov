<?php

namespace App\Services\CrmMail;

use App\Models\CommercialDocument;
use App\Models\CrmMailThread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CrmMailClientContext
{
    /** Load document indicators for an already access-filtered page, without loading the history. */
    public function preloadListDocuments(Collection $threads): void
    {
        if ($threads->isEmpty()) {
            return;
        }

        $ids = $threads->pluck('id');
        $companies = $threads->pluck('crm_counterparty_id')->filter()->unique();
        $emails = $threads->map(fn ($thread) => mb_strtolower(trim((string) $thread->participant_email)))->unique();
        $visible = CrmMailThread::query()->visibleTo(auth()->user())
            ->where('status', '!=', 'spam')
            ->where(fn (Builder $q) => $q->whereIn('crm_counterparty_id', $companies)
                ->orWhereIn(DB::raw('LOWER(participant_email)'), $emails))
            ->select(['id', 'crm_counterparty_id', 'participant_email']);

        $documents = CommercialDocument::query()
            ->leftJoinSub($visible, 'related', 'related.id', '=', 'commercial_documents.crm_mail_thread_id')
            ->where(fn (Builder $q) => $q->whereNotNull('related.id')
                ->orWhereIn('commercial_documents.crm_mail_thread_id', $ids)
                ->orWhere(fn (Builder $q) => $q->whereNull('commercial_documents.crm_mail_thread_id')
                    ->whereIn('commercial_documents.crm_counterparty_id', $companies)))
            ->select(['commercial_documents.id', 'commercial_documents.crm_mail_thread_id',
                'commercial_documents.crm_counterparty_id', 'type', 'status', 'ai_assisted',
                'issued_at', 'created_at', 'revision_number', 'related.id as related_id',
                'related.crm_counterparty_id as related_company', 'related.participant_email as related_email'])
            ->orderByDesc('commercial_documents.id')->get();

        foreach ($threads as $thread) {
            $company = $thread->crm_counterparty_id;
            $email = mb_strtolower(trim((string) $thread->participant_email));
            $history = $documents->filter(function (CommercialDocument $doc) use ($company, $email): bool {
                if ($doc->crm_mail_thread_id === null) {
                    return $company && $company == $doc->crm_counterparty_id;
                }

                return $doc->related_id !== null && (($company && $company == $doc->related_company)
                    || ((! $company || $email !== '') && $doc->related_email !== null
                        && mb_strtolower($doc->related_email) === $email));
            });
            $thread->setRelation('clientHistoryCommercialDocuments', $history);
            $thread->setRelation('mailListQuotes', $documents->where('crm_mail_thread_id', $thread->id)
                ->where('type', 'quote')->where('status', '!=', 'cancelled'));
        }
    }

    /** @return Collection<int, CrmMailThread> */
    public function threads(CrmMailThread $thread): Collection
    {
        if ($thread->relationLoaded('clientHistoryThreads')) {
            return $thread->getRelation('clientHistoryThreads');
        }

        $threads = $this->relatedThreadsQuery($thread)
            ->with('assignedUser')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        $thread->setRelation('clientHistoryThreads', $threads);

        return $threads;
    }

    /** @return Collection<int, CommercialDocument> */
    public function commercialDocuments(CrmMailThread $thread): Collection
    {
        if ($thread->relationLoaded('clientHistoryCommercialDocuments')) {
            return $thread->getRelation('clientHistoryCommercialDocuments');
        }

        $relatedThreadIds = $this->threads($thread)->pluck('id');

        $documents = CommercialDocument::query()
            ->where(function (Builder $query) use ($thread, $relatedThreadIds): void {
                if ($thread->crm_counterparty_id) {
                    $query->where(function (Builder $counterpartyDocuments) use ($thread, $relatedThreadIds): void {
                        $counterpartyDocuments
                            ->where('crm_counterparty_id', $thread->crm_counterparty_id)
                            ->where(function (Builder $visibleDocuments) use ($relatedThreadIds): void {
                                $visibleDocuments->whereNull('crm_mail_thread_id');

                                if ($relatedThreadIds->isNotEmpty()) {
                                    $visibleDocuments->orWhereIn('crm_mail_thread_id', $relatedThreadIds);
                                }
                            });
                    });

                    if ($relatedThreadIds->isNotEmpty()) {
                        $query->orWhereIn('crm_mail_thread_id', $relatedThreadIds);
                    }

                    return;
                }

                $query->whereIn('crm_mail_thread_id', $relatedThreadIds);
            })
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get();

        $thread->setRelation('clientHistoryCommercialDocuments', $documents);

        return $documents;
    }

    public function latestQuote(CrmMailThread $thread): ?CommercialDocument
    {
        return $this->commercialDocuments($thread)
            ->where('type', 'quote')
            ->where('status', '!=', 'cancelled')
            ->sortByDesc(fn (CommercialDocument $document): array => [
                $document->issued_at?->timestamp ?? $document->created_at?->timestamp ?? 0,
                (int) ($document->revision_number ?: 1),
                $document->id,
            ])
            ->first();
    }

    public function effectiveSalesStage(CrmMailThread $thread): ?string
    {
        if (filled($thread->sales_stage)) {
            return $thread->sales_stage;
        }

        return $this->commercialDocuments($thread)->contains(
            fn (CommercialDocument $document): bool => $document->type === 'quote'
                && (int) $document->crm_mail_thread_id === (int) $thread->id
                && in_array($document->status, ['sent', 'needs_revision', 'accepted', 'paid'], true),
        ) ? 'proposal_sent' : null;
    }

    public function previousThread(CrmMailThread $thread): ?CrmMailThread
    {
        return $this->threads($thread)->first(
            fn (CrmMailThread $related): bool => ! $related->is($thread),
        );
    }

    public function historySummary(CrmMailThread $thread): string
    {
        $threads = $this->threads($thread);
        $quotes = $this->commercialDocuments($thread)
            ->where('type', 'quote')
            ->where('status', '!=', 'cancelled')
            ->count();

        $parts = [trans_choice('{0} Нет других переписок|{1} :count переписка|[2,4] :count переписки|[5,*] :count переписок', $threads->count(), [
            'count' => $threads->count(),
        ])];

        if ($quotes > 0) {
            $parts[] = 'КП: '.$quotes;
        }

        return implode(' · ', $parts);
    }

    private function relatedThreadsQuery(CrmMailThread $thread): Builder
    {
        $email = mb_strtolower(trim((string) $thread->participant_email));

        return CrmMailThread::query()
            ->visibleTo(auth()->user())
            ->where('status', '!=', 'spam')
            ->where(function (Builder $query) use ($thread, $email): void {
                if ($thread->crm_counterparty_id) {
                    $query->where('crm_counterparty_id', $thread->crm_counterparty_id);

                    if ($email !== '') {
                        $query->orWhereRaw('LOWER(participant_email) = ?', [$email]);
                    }

                    return;
                }

                $query->whereRaw('LOWER(participant_email) = ?', [$email]);
            });
    }
}

<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Models\CommercialDocumentAccountSave;
use App\Models\CommercialDocumentPortalLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CommercialOfferAccount
{
    public const PENDING_KEY = 'commercial_offer.pending_account_save';

    public function isRecipient(?User $user, CommercialDocument $document): bool
    {
        return $user && $user->hasVerifiedEmail() && $document->type === 'quote'
            && filled($document->client_email) && mb_strtolower(trim($user->email)) === mb_strtolower(trim($document->client_email));
    }

    public function save(CommercialDocumentPortalLink $link, User $user): CommercialDocumentAccountSave
    {
        return DB::transaction(function () use ($link, $user) {
            $document = CommercialDocument::lockForUpdate()->findOrFail($link->commercial_document_id);
            $link = CommercialDocumentPortalLink::lockForUpdate()->findOrFail($link->id);
            if ($link->commercial_document_id !== $document->id || ! $link->isUsable()) {
                throw ValidationException::withMessages(['account_save' => 'Срок ссылки истёк или доступ отозван. Попросите менеджера обновить предложение.']);
            }
            if (! $this->isRecipient($user->fresh(), $document)) {
                throw ValidationException::withMessages(['account_save' => 'Сохранить это КП можно только в аккаунте с подтверждённым email получателя. Войдите в подходящий аккаунт или обратитесь к менеджеру.']);
            }
            $saved = CommercialDocumentAccountSave::firstOrCreate(['user_id' => $user->id, 'commercial_document_id' => $document->id], ['portal_link_id' => $link->id]);
            if ($saved->portal_link_id !== $link->id) {
                $saved->update(['portal_link_id' => $link->id]);
            }

            return $saved;
        });
    }

    public function remember(CommercialDocumentPortalLink $link, Request $request): void
    {
        $request->session()->put(self::PENDING_KEY, ['link_id' => $link->id, 'issued_at' => now()->timestamp]);
        $request->session()->put('url.intended', route('commercial-portal.show', $link->public_id));
    }

    public function pendingUrl(Request $request): ?string
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ! is_int($pending['link_id'] ?? null) || ! is_int($pending['issued_at'] ?? null)
            || $pending['issued_at'] > now()->timestamp || $pending['issued_at'] < now()->subMinutes(30)->timestamp) {
            return null;
        }
        $link = CommercialDocumentPortalLink::find($pending['link_id']);

        return $link?->isUsable() ? route('commercial-portal.show', $link->public_id) : null;
    }

    public function resume(CommercialDocumentPortalLink $link, Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ($pending['link_id'] ?? null) !== $link->id || ! $request->user()?->hasVerifiedEmail()) {
            return null;
        }
        $url = $this->pendingUrl($request);
        $request->session()->forget(self::PENDING_KEY);
        if (! $url) {
            return ['error' => true, 'text' => 'Сохранение не завершено: время входа истекло. Нажмите «Сохранить КП в личном кабинете» ещё раз.'];
        }
        try {
            $this->save($link, $request->user());

            return ['error' => false, 'text' => 'КП сохранено в личном кабинете, в разделе «Мои КП».'];
        } catch (ValidationException $e) {
            return ['error' => true, 'text' => $e->validator->errors()->first()];
        }
    }

    public function isSaved(CommercialDocumentPortalLink $link, ?User $user): bool
    {
        return $this->isRecipient($user, $link->document) && CommercialDocumentAccountSave::where('user_id', $user->id)->where('commercial_document_id', $link->commercial_document_id)->exists();
    }
}

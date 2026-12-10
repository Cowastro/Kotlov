<?php

namespace App\Filament\Resources\CommercialDocuments\Pages;

use App\Filament\Pages\RequestSelection;
use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Models\CrmMailThread;
use App\Models\Product;
use App\Services\CommercialDocuments\CommercialDocumentClientResolver;
use App\Services\CommercialDocuments\CommercialDocumentWorkflow;
use App\Services\CommercialDocuments\MailQuoteHandoff;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateCommercialDocument extends CreateRecord
{
    protected static string $resource = CommercialDocumentResource::class;

    #[Locked]
    public ?int $mailHandoffThreadId = null;

    #[Locked]
    public string $mailHandoffType = 'quote';

    public bool $createMailDraft = false;

    public bool $aiAssisted = false;

    public function mount(): void
    {
        $requestedThread = (int) request()->query('mail_thread', 0);
        $stagedThread = (int) session()->get('commercial_document_mail_handoff_thread_id', 0);
        if ($requestedThread) {
            $requestedType = (string) request()->query('mail_document_type', 'quote');
            abort_unless(in_array($requestedType, ['quote', 'invoice'], true), 422);
            $stagedType = session()->get('commercial_document_mail_handoff_type', 'quote');
            $thread = CrmMailThread::findOrFail($requestedThread);
            app(MailQuoteHandoff::class)->authorize($thread);
            if ($existing = app(MailQuoteHandoff::class)->linkedDocument($thread, $requestedType)) {
                if ($stagedThread === $requestedThread && $stagedType === $requestedType) {
                    session()->forget(['commercial_document_mail_handoff_thread_id', 'commercial_document_mail_handoff_type', 'commercial_document_prefill', 'commercial_document_items', 'commercial_document_create_mail_draft', 'commercial_document_product_ids', 'commercial_document_product_quantities']);
                }
                $this->redirect(CommercialDocumentResource::getUrl('view', ['record' => $existing]));

                return;
            }
            if ($stagedThread !== $requestedThread || $stagedType !== $requestedType) {
                Notification::make()->warning()->title('Подготовьте документ из исходной переписки ещё раз')->body('Предзаполнение относится к другой вкладке или уже использовано.')->send();
                $this->redirect(CrmMailThreadResource::getUrl('view', ['record' => $thread]));

                return;
            }
            $this->mailHandoffThreadId = session()->pull('commercial_document_mail_handoff_thread_id');
            $this->mailHandoffType = session()->pull('commercial_document_mail_handoff_type', 'quote');
        } elseif ($stagedThread) {
            // A manual create must not consume another tab's mail handoff.
            parent::mount();

            return;
        }
        parent::mount();
        $this->createMailDraft = (bool) session()->pull('commercial_document_create_mail_draft', false);
        $this->aiAssisted = $this->createMailDraft;
        $prefill = session()->pull('commercial_document_prefill', []);
        $snapshotItems = session()->pull('commercial_document_items', []);
        if ($this->mailHandoffThreadId) {
            $this->createMailDraft = false;
            $this->aiAssisted = false;
            $prefill['crm_mail_thread_id'] = $this->mailHandoffThreadId;
            $prefill['type'] = $this->mailHandoffType;
        }
        $productIds = collect(session()->pull('commercial_document_product_ids', []))->map(fn ($id): int => (int) $id)->filter()->unique();
        $quantities = session()->pull('commercial_document_product_quantities', []);
        $defaultDiscount = min(100, max(0, (float) ($prefill['client_default_discount_percent'] ?? 0)));
        if ($productIds->isEmpty() && ! $snapshotItems) {
            if ($prefill !== []) {
                $this->form->fill(array_merge($this->data, $prefill));
            }

            return;
        }

        $items = $snapshotItems ?: Product::query()->whereIn('id', $productIds)->get()->map(function (Product $product) use ($quantities, $defaultDiscount): array {
            $quantity = max(0.001, (float) ($quantities[$product->id] ?? 1));

            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'unit' => $product->unit ?: 'шт.',
                'quantity' => $quantity,
                'unit_price' => (float) $product->price,
                'discount_percent' => $defaultDiscount,
                'vat_rate' => 20,
                'line_total' => round((float) $product->price * $quantity * (1 - ($defaultDiscount / 100)), 2),
            ];
        })->all();

        $this->form->fill(array_merge($this->data, $prefill));

        // A relationship repeater reloads its state from the (still unsaved)
        // document while the form is being filled. On the create page that
        // relationship is empty, so passing `items` to fill() is overwritten
        // by a blank default row. Hydrate the prepared rows afterwards.
        $itemsRepeater = $this->form->getComponentByStatePath('items');
        if ($itemsRepeater instanceof Repeater) {
            $hydratedItems = [];
            foreach ($items as $item) {
                $hydratedItems[$itemsRepeater->generateUuid() ?? count($hydratedItems)] = $item;
            }

            $itemsRepeater->rawState($hydratedItems);
        }
    }

    public function hasDatabaseTransactions(): bool
    {
        return (bool) $this->mailHandoffThreadId || parent::hasDatabaseTransactions();
    }

    protected function handleRecordCreation(array $data): Model
    {
        if ($this->mailHandoffThreadId) {
            return DB::transaction(function () use ($data) {
                $thread = CrmMailThread::lockForUpdate()->findOrFail($this->mailHandoffThreadId);
                app(MailQuoteHandoff::class)->authorize($thread);
                if (app(MailQuoteHandoff::class)->documentQuery($thread, $this->mailHandoffType)->lockForUpdate()->first(['id'])) {
                    throw ValidationException::withMessages(['data.items' => $this->mailHandoffType === 'invoice'
                        ? 'Счёт этой переписки уже сохранён. Вернитесь в письмо и нажмите «Открыть счёт».'
                        : 'КП этой переписки уже сохранено. Вернитесь в письмо и нажмите «Открыть КП».']);
                }
                $data['crm_mail_thread_id'] = $thread->id;
                $data['type'] = $this->mailHandoffType;
                $data['status'] = 'draft';

                return parent::handleRecordCreation($data);
            });
        }
        $record = parent::handleRecordCreation($data);
        if ($this->aiAssisted) {
            $record->forceFill(['ai_assisted' => true])->save();
        }

        return $record;
    }

    protected function afterCreate(): void
    {
        $record = $this->record;
        app(CommercialDocumentClientResolver::class)->sync($record);
        $record->recalculate();
        $record->refresh();

        if ($this->createMailDraft && filter_var((string) $record->client_email, FILTER_VALIDATE_EMAIL)) {
            try {
                app(CommercialDocumentWorkflow::class)->createMailDraft($record, auth()->user());
                Notification::make()
                    ->success()
                    ->title('КП и письмо готовы')
                    ->body('PDF приложен к черновику письма. Проверьте его и отправьте клиенту.')
                    ->send();
            } catch (\Throwable $exception) {
                Notification::make()->warning()->title('КП создано, письмо не сформировано')
                    ->body($exception->getMessage())->send();
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fromRequest')
                ->label('Загрузить заявку (ИИ)')
                ->icon('heroicon-o-document-magnifying-glass')
                ->color('warning')
                ->url(RequestSelection::getUrl()),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return CommercialDocumentResource::getUrl('view', ['record' => $this->record]);
    }
}

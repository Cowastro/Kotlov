<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Services\OfficeAssistant\SupplierQuoteReview;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Text;
use Illuminate\Validation\ValidationException;

final class SupplierQuoteReviewAction
{
    public static function make(): Action
    {
        return Action::make('prepareSupplierQuote')->label('КП по ответу поставщика')->icon('heroicon-o-document-text')
            ->visible(function (CrmMailThread $record): bool {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->first();

                return $case && ! empty($case->payload['supplier_replies']) && app(SupplierQuoteReview::class)->canReview($case, auth()->user());
            })
            ->modalHeading('Сверка ответа и счёта поставщика')
            ->modalDescription('Подтвердите характеристики по источникам и розничную цену каждой позиции. Создаётся только черновик КП. Ничего не отправляется; счёт и резерв не создаются.')
            ->modalSubmitActionLabel('Подготовить черновик КП')
            ->fillForm(function (CrmMailThread $record) {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                $review = app(SupplierQuoteReview::class)->inspect($case, auth()->user());

                return ['version' => $case->version, 'fingerprint' => $review['fingerprint'], 'prices' => array_map(fn ($row) => [
                    'product_id' => $row['product_id'], 'label' => $row['sku'].' · '.$row['quantity'].' '.$row['unit'],
                    'unit_price' => $row['unit_price'],
                ], $review['rows']), 'approved' => false];
            })
            ->schema([
                Hidden::make('version')->required(), Hidden::make('fingerprint')->required(),
                Text::make(function (CrmMailThread $record) {
                    $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                    $review = app(SupplierQuoteReview::class)->inspect($case, auth()->user());

                    return $review['issues'] ? implode("\n", $review['issues']) : 'Закупка и обязательные характеристики подтверждены. Проверьте розничные цены ниже.';
                }),
                Repeater::make('prices')->label('Розничные цены, BYN за единицу')->addable(false)->deletable(false)->reorderable(false)->schema([
                    Hidden::make('product_id')->required(),
                    TextInput::make('label')->label('Позиция')->disabled()->dehydrated(false),
                    TextInput::make('unit_price')->label('Согласованная розничная цена, BYN')->numeric()->minValue(0.01)->rule('decimal:0,2')->required(),
                ]),
                Checkbox::make('approved')->label('Утверждаю розничные цены для клиента')->accepted()->required(),
            ])
            ->action(function (CrmMailThread $record, array $data, $livewire, $schema) {
                $case = OfficeAssistantCase::where('mail_thread_id', $record->id)->firstOrFail();
                try {
                    $document = app(SupplierQuoteReview::class)->prepare($case->id, (int) $data['version'], $data['fingerprint'], $data['prices'], (bool) $data['approved'], auth()->user());
                } catch (\RuntimeException $exception) {
                    throw ValidationException::withMessages([$schema->getStatePath().'.prices' => $exception->getMessage()]);
                }
                $livewire->redirect(CommercialDocumentResource::getUrl('view', ['record' => $document], panel: 'admin'));
            });
    }
}

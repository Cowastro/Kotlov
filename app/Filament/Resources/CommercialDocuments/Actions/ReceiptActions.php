<?php

namespace App\Filament\Resources\CommercialDocuments\Actions;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Models\CommercialDocument;
use App\Services\CommercialDocuments\InvoiceReceipts;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;

class ReceiptActions
{
    public static function review(): Action
    {
        $service = app(InvoiceReceipts::class);

        return Action::make('review_receipts')->label('Сверить приходы')->color('gray')
            ->visible(fn (CommercialDocument $record) => $record->type === 'invoice' && auth()->user()->isAdmin())
            ->modalWidth('6xl')->modalDescription('Сверка с последней загрузкой из 1С. Разница показывает остаток по выбранным счетам. Она не меняет склад.')
            ->modalSubmitAction(fn (Action $action, CommercialDocument $record) => $service->editable($record) ? $action->label('Подтвердить связи в счёте') : false)
            ->modalCancelActionLabel('Закрыть')
            ->schema([
                Hidden::make('stamp')->live(),
                Select::make('others')->label('Дополнительно учесть счета этого покупателя')->multiple()->options(fn (CommercialDocument $record) => $service->peers($record)->pluck('number', 'id'))->live()->afterStateUpdated(fn (Set $set) => $set('stamp', null)),
                TextInput::make('year')->label('Год поступлений')->numeric()->default(fn (CommercialDocument $record) => $record->issued_at->year)->required()->live(onBlur: true)->afterStateUpdated(fn (Set $set) => $set('stamp', null)),
                TextInput::make('numbers')->label('Номера поступлений 1С')->placeholder('660, 661, 662, 663')->required()->maxLength(500)->live(onBlur: true)->afterStateUpdated(fn (Set $set) => $set('stamp', null))
                    ->suffixAction(Action::make('matchReceipts')->label('Сверить')->button()->action(function (CommercialDocument $record, Get $get, Set $set) use ($service) {
                        $set('stamp', null);
                        try {
                            $r = $service->report($record, (string) $get('numbers'), (int) $get('year'), $get('others') ?? []);
                            $set('choices', $r['suggestions']);
                            $set('stamp', $r['stamp']);
                        } catch (DomainException $e) {
                            Notification::make()->warning()->title($e->getMessage())->send();
                        }
                    })),
                Group::make()->schema(function (CommercialDocument $record, Get $get) use ($service) {
                    if (! $get('stamp')) {
                        return [];
                    }
                    try {
                        $r = $service->report($record, (string) $get('numbers'), (int) $get('year'), $get('others') ?? [], $get('choices') ?? []);
                    } catch (DomainException $e) {
                        return [Placeholder::make('problem')->hiddenLabel()->content($e->getMessage())];
                    }
                    $fields = [];
                    foreach ($r['labels'] as $id => $name) {
                        $fields[] = Select::make('choices.'.$id)->label($name)->options($r['options'][$id])->searchable()->live()->placeholder('Уточнить карточку');
                    }
                    $fields[] = Placeholder::make('result')->hiddenLabel()->content(new HtmlString(view('filament.commercial-documents.receipt-review', $r)->render()));

                    return $fields;
                })])->action(function (CommercialDocument $record, array $data, Action $action) use ($service) {
                    abort_unless(auth()->user()->isAdmin(), 403);
                    try {
                        $service->confirm($record, $data);
                        Notification::make()->success()->title('Связи сохранены в счёте')->send();

                        return redirect()->to(request()->header('X-Livewire') ? CommercialDocumentResource::getUrl('view', ['record' => $record]) : url()->current());
                    } catch (DomainException $e) {
                        Notification::make()->warning()->title($e->getMessage())->send();
                        $action->halt();
                    }
                });
    }
}

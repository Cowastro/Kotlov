<?php

namespace App\Filament\Resources\ContactRequests\Actions;

use App\Filament\Resources\ContactRequests\ContactRequestResource;
use App\Models\ContactCheckoutLink;
use App\Models\ContactRequest;
use App\Models\Product;
use App\Services\Crm\ContactCheckoutOffers;
use App\Services\SmsByClient;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;

final class ContactCheckoutLinkActions
{
    public static function latest(ContactRequest $lead): ?ContactCheckoutLink
    {
        return ContactCheckoutLink::where('contact_request_id', $lead->id)->whereNull('order_id')
            ->whereNull('revoked_at')->where('expires_at', '>', now())->latest('id')->first();
    }

    public static function create(ContactRequest $lead): Action
    {
        return Action::make('prepareCheckoutLink')->label('Ссылка на оформление')->icon('heroicon-o-link')
            ->authorize(fn () => app(ContactCheckoutOffers::class)->canManage($lead->fresh(), auth()->user()))
            ->visible(fn () => app(ContactCheckoutOffers::class)->canManage($lead, auth()->user()))
            ->modalSubmitActionLabel('Создать ссылку')
            ->modalDescription('Подготовка ссылки не создаёт заказ и не отправляет SMS. Срок — 24 часа. Новая ссылка отменяет предыдущую.')
            ->schema([
                Select::make('product_id')->label('Товар')->required()->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search) => Product::where('is_active', true)->where('is_archived', false)
                        ->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%'))
                        ->limit(40)->get()->mapWithKeys(fn ($row) => [$row->id => $row->name.' · '.$row->sku])->all())
                    ->getOptionLabelUsing(fn ($value) => ($p = Product::find($value)) ? $p->name.' · '.$p->sku : null)
                    ->afterStateUpdated(function ($state, Set $set) {
                        $set('retail_price', Product::find($state)?->price);
                        $set('approved', false);
                    }),
                TextInput::make('quantity')->label('Количество, шт.')->integer()->minValue(1)->maxValue(999)->default(1)->required(),
                TextInput::make('retail_price')->label('Утверждённая розничная цена, BYN за шт.')->numeric()->minValue(0.01)->maxValue(9999999.99)->required(),
                Checkbox::make('approved')->label('Утверждаю розничную цену для клиента')->accepted()->required(),
            ])
            ->action(function (array $data, $livewire) use ($lead) {
                app(ContactCheckoutOffers::class)->create($lead, auth()->user(), $data);
                Notification::make()->title('Ссылка подготовлена. Проверьте и скопируйте текст SMS.')->success()->send();
                $livewire->redirect(ContactRequestResource::getUrl('view', ['record' => $lead], panel: 'admin'));
            });
    }

    public static function send(ContactRequest $lead): Action
    {
        return Action::make('sendCheckoutLinkSms')->label('Отправить ссылку по SMS')->icon('heroicon-o-paper-airplane')
            ->authorize(fn () => app(ContactCheckoutOffers::class)->canManage($lead->fresh(), auth()->user()))
            ->visible(fn () => app(SmsByClient::class)->configuredForSms()
                && app(ContactCheckoutOffers::class)->canManage($lead, auth()->user()) && self::latest($lead))
            ->requiresConfirmation()->modalHeading('Отправить SMS клиенту?')
            ->modalDescription(fn () => ($link = self::latest($lead)) ? app(ContactCheckoutOffers::class)->smsText($link) : 'Ссылка недоступна.')
            ->action(function () use ($lead) {
                $link = self::latest($lead);
                abort_unless($link, 409);
                app(ContactCheckoutOffers::class)->sendSms($link, auth()->user());
                Notification::make()->title('SMS передано оператору')->success()->send();
            });
    }
}

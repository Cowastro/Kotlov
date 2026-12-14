<?php

namespace App\Filament\Resources\Products\Actions;

use App\Models\Product;
use App\Models\User;
use App\Services\Pricing\SupplierRetailPrice;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/** The price a supplier import proposed for a held card: a manager applies it (and lifts the hold) or dismisses it. */
final class RetailProposalAction
{
    public static function make(): Action
    {
        return Action::make('retail_proposal')
            ->label(fn (Product $record): string => 'Предложение цены: '.number_format((float) $record->openRetailProposal?->proposed_price, 2, '.', ' ').' BYN')
            ->icon('heroicon-o-light-bulb')
            ->color('warning')
            ->visible(fn (Product $record): bool => $record->openRetailProposal !== null && self::manager())
            ->modalHeading('Предложение розничной цены')
            ->modalDescription(function (Product $record): string {
                $p = $record->openRetailProposal;

                return sprintf('Было: %s BYN. Станет: %s BYN — минимальная %s поставщика «%s». Карточка ждёт подтверждения цены, импорт её не менял.',
                    number_format((float) $p->current_price, 2, '.', ' '), number_format((float) $p->proposed_price, 2, '.', ' '),
                    $p->basis === 'market' ? 'рыночная цена' : 'РРЦ', $p->supplier?->name ?? '—');
            })
            ->modalSubmitActionLabel('Применить и снять подтверждение')
            ->extraModalFooterActions(fn (Product $record): array => [
                Action::make('dismiss_retail_proposal')->label('Отклонить')->color('gray')->cancelParentActions()
                    ->action(function () use ($record): void {
                        abort_unless(self::manager(), 403);
                        app(SupplierRetailPrice::class)->dismiss($record->openRetailProposal, (int) auth()->id());
                        Notification::make()->title('Предложение отклонено')->send();
                    }),
            ])
            ->action(function (Product $record): void {
                abort_unless(self::manager(), 403);
                app(SupplierRetailPrice::class)->accept($record->openRetailProposal, (int) auth()->id());
                Notification::make()->success()->title('Цена применена')->send();
            });
    }

    private static function manager(): bool
    {
        return auth()->user() instanceof User && auth()->user()->isManager();
    }
}

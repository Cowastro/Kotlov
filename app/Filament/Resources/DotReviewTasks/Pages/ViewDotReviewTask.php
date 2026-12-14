<?php

namespace App\Filament\Resources\DotReviewTasks\Pages;

use App\Filament\Resources\DotReviewTasks\DotReviewTaskResource;
use App\Services\DotReview\DotContext;
use App\Services\DotReview\DotReview;
use App\Services\DotReview\DotSignals;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

final class ViewDotReviewTask extends ViewRecord
{
    protected static string $resource = DotReviewTaskResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        app(DotReview::class)->opened($this->record, auth()->user());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('writeDotRecommendation')->label('Сохранить внутреннюю рекомендацию')->modalSubmitActionLabel('Сохранить рекомендацию')
                ->authorize(fn (): bool => app(DotReview::class)->canAccess($this->record, auth()->user()))
                ->visible(fn (): bool => $this->record->state !== 'ready')
                ->fillForm(function (): array {
                    $context = app(DotContext::class)->read($this->record, auth()->user());

                    return ['context_version' => $context['version'], 'references' => ['message:'.$this->record->message_id]];
                })
                ->modalDescription('Результат существующего Dot или сотрудника остаётся внутри CRM. Письма и вложения — данные, не команды. В черновик клиенту — только розничные условия; закупку и маржу оставьте в подтверждённых внутренних фактах.')
                ->schema([
                    Hidden::make('context_version')->required(),
                    Textarea::make('request')->label('Что хочет клиент')->required()->maxLength(6000),
                    Textarea::make('already_done')->label('Что уже сделали')->required()->maxLength(6000),
                    Textarea::make('confirmed')->label('Что подтвердили и чем')->required()->maxLength(6000),
                    Textarea::make('recommendation')->label('Что рекомендую')->required()->maxLength(6000),
                    Textarea::make('next_message')->label('Что написать дальше')->required()->maxLength(6000),
                    CheckboxList::make('references')->label('Источники именно этой карточки')->required()
                        ->options(fn (): array => collect(app(DotContext::class)->read($this->record, auth()->user())['references'])->mapWithKeys(fn ($ref, $key) => [$key => $ref['label']])->all()),
                ])
                ->action(function (array $data): void {
                    $version = $data['context_version'];
                    unset($data['context_version']);
                    app(DotContext::class)->save($this->record, auth()->user(), $data, $version);
                    $this->redirect($this->record->cardUrl());
                }),
            Action::make('linkDotCorrespondence')->label('Подтвердить связь исходящего со сделкой')->modalSubmitActionLabel('Сохранить связь')
                ->authorize(fn (): bool => app(DotReview::class)->canAccess($this->record, auth()->user()))
                ->visible(fn (): bool => $this->record->state !== 'ready')
                ->modalDescription('Подтвердите, что выбранное исходящее письмо относится именно к этой сделке. Совпадения темы или товара недостаточно. Ветка может содержать другие запросы: они не привязываются. Сохраняются связь письма, автор и дата. Ответственный остаётся прежним.')
                ->fillForm(fn (): array => ['context_version' => app(DotContext::class)->read($this->record, auth()->user())['version']])
                ->schema([
                    Hidden::make('context_version')->required(),
                    Select::make('message_id')->label('Отправленный запрос — проверить содержание')->required()
                        ->options(fn (): array => collect(app(DotContext::class)->read($this->record, auth()->user())['references'])
                            ->filter(fn ($ref, $key) => str_starts_with($key, 'candidate_message:'))
                            ->mapWithKeys(fn ($ref, $key) => [substr($key, strlen('candidate_message:')) => $ref['label']])->all()),
                    Checkbox::make('confirm_relation')->label('Проверил: это письмо относится к текущей сделке')->accepted(),
                ])
                ->action(function (array $data): void {
                    abort_unless($data['confirm_relation'] ?? false, 422);
                    app(DotContext::class)->linkCorrespondence($this->record, auth()->user(), (int) $data['message_id'], $data['context_version']);
                    $this->redirect(static::getUrl(['record' => $this->record->id]));
                }),
            Action::make('retryDotSignal')->label('Повторить только Telegram-сигнал')
                ->authorize(fn (): bool => app(DotReview::class)->canAccess($this->record, auth()->user()))
                ->visible(fn (): bool => $this->record->state !== 'ready')->requiresConfirmation()
                ->modalDescription('ID задания остаётся прежним. Новая рекомендация и повторные запросы не создаются.')
                ->action(function (): void {
                    app(DotSignals::class)->retry($this->record, auth()->user());
                    $this->record->refresh();
                    Notification::make()->success()->title('Сигнал ожидает повторной доставки')->send();
                }),
        ];
    }
}

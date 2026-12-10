<?php

namespace App\Filament\Resources\DotReviewTasks;

use App\Filament\Resources\DotReviewTasks\Pages\ListDotReviewTasks;
use App\Filament\Resources\DotReviewTasks\Pages\ViewDotReviewTask;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Services\DotReview\DotReview;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DotReviewTaskResource extends Resource
{
    protected static ?string $model = DotReviewTask::class;

    protected static ?string $navigationLabel = 'Разбор Dot';

    protected static ?string $modelLabel = 'задание Dot';

    protected static ?string $pluralModelLabel = 'Задания текущему Dot';

    protected static ?string $slug = 'dot-review-tasks';

    public static function getNavigationGroup(): ?string
    {
        return 'Почта и лиды';
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->is_active && auth()->user()?->isManager();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canView(Model $record): bool
    {
        return app(DotReview::class)->canAccess($record, auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        $actor = auth()->user();
        $ids = DotReviewConnection::settings()->mailbox_ids;

        return parent::getEloquentQuery()->with(['thread.mailbox', 'sourceThread.mailbox', 'message'])
            ->whereHas('thread', fn ($q) => $q->visibleTo($actor)->whereIn('mailbox_id', $ids)
                ->whereHas('mailbox', fn ($m) => $m->where('is_enabled', true)->whereDoesntHave('users')->whereNotIn('email', array_keys(CrmMailbox::SERVICE_MAILBOXES))))
            ->whereHas('sourceThread', fn ($q) => $q->visibleTo($actor)->whereIn('mailbox_id', $ids)
                ->whereHas('mailbox', fn ($m) => $m->where('is_enabled', true)->whereDoesntHave('users')->whereNotIn('email', array_keys(CrmMailbox::SERVICE_MAILBOXES))))
            ->whereHas('message', fn ($m) => $m->whereColumn('crm_mail_messages.thread_id', 'dot_review_tasks.source_thread_id'));
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('id')->label('Задание')->formatStateUsing(fn ($state): string => 'DOT-'.$state)->sortable(),
            TextColumn::make('thread_id')->label('Карточка')->formatStateUsing(fn ($state): string => '№'.$state)->searchable(),
            TextColumn::make('thread.subject')->label('Сделка')->searchable()->wrap(),
            TextColumn::make('thread.sales_stage')->label('Стадия сделки')->formatStateUsing(fn ($state): string => CrmMailThread::SALES_STAGES[$state] ?? 'Не задана'),
            TextColumn::make('event_type')->label('Событие')->formatStateUsing(fn ($state): string => DotReviewTask::TYPES[$state] ?? $state),
            TextColumn::make('state')->label('Результат')->badge()->formatStateUsing(fn ($state): string => $state === 'ready' ? 'Рекомендация сохранена' : 'Ожидает результата'),
            TextColumn::make('signal_state')->label('Доставка сигнала')->formatStateUsing(fn ($state): string => DotReviewTask::SIGNALS[$state] ?? $state),
            TextColumn::make('created_at')->label('Создано (Минск)')->dateTime('d.m.Y H:i', 'Europe/Minsk'),
        ])->recordActions([ViewAction::make()])->toolbarActions([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([ViewEntry::make('dot_task')->hiddenLabel()->view('filament.dot-review.task')]);
    }

    public static function getPages(): array
    {
        return ['index' => ListDotReviewTasks::route('/'), 'view' => ViewDotReviewTask::route('/{record}')];
    }
}

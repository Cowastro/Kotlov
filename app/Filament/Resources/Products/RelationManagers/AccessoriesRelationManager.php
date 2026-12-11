<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rule;

final class AccessoriesRelationManager extends RelationManager
{
    protected static string $relationship = 'accessoryLinks';

    protected static ?string $title = 'Аксессуары и комплектующие';

    protected static ?string $recordTitleAttribute = 'compatibility_note';

    public function isReadOnly(): bool
    {
        return ! auth()->user()?->is_active || ! auth()->user()?->isManager()
            || ! ProductResource::canEdit($this->getOwnerRecord());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('accessory_product_id')->label('Аксессуар — точный товар и артикул')->required()->searchable()
                ->getSearchResultsUsing(fn (string $search) => Product::whereKeyNot($this->getOwnerRecord()->id)->where(function ($q) use ($search) {
                    $q->where('name', 'like', '%'.$search.'%')->orWhere('sku', 'like', '%'.$search.'%');
                })->limit(30)->get()->mapWithKeys(fn ($p) => [$p->id => $p->sku.' · '.$p->name])->all())
                ->getOptionLabelUsing(fn ($value) => ($p = Product::find($value)) ? $p->sku.' · '.$p->name : null)
                ->rules(fn ($record) => [Rule::notIn([$this->getOwnerRecord()->id]), Rule::exists('products', 'id'), Rule::unique('product_accessories', 'accessory_product_id')->where('product_id', $this->getOwnerRecord()->id)->ignore($record?->id)]),
            Select::make('kind')->label('Тип связи')->options(['option' => 'Дополнительная опция', 'part' => 'Комплектующая'])->default('option')->required(),
            Textarea::make('compatibility_note')->label('Пояснение покупателю')->helperText('Точная модель, размер, цвет. Не указывайте закупочные цены или внутренние данные.')->maxLength(255)->required(),
            Textarea::make('evidence')->label('Основание совместимости — только внутри CRM')->helperText('Инструкция, артикул и страница производителя или проверенное подтверждение поставщика.')->required(),
            Toggle::make('is_confirmed')->label('Совместимость проверена')->helperText('На сайте появится только после подтверждения и публикации самого аксессуара.')->default(false),
        ]);
    }

    private function approval(array $data): array
    {
        abort_if($this->isReadOnly(), 403);

        return array_replace($data, ['confirmed_by' => ($data['is_confirmed'] ?? false) ? auth()->id() : null, 'confirmed_at' => ($data['is_confirmed'] ?? false) ? now() : null]);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('accessory.sku')->label('Артикул')->searchable(), TextColumn::make('accessory.name')->label('Аксессуар')->wrap(),
            TextColumn::make('kind')->label('Тип')->formatStateUsing(fn ($state) => $state === 'option' ? 'Дополнительная опция' : 'Комплектующая'),
            TextColumn::make('compatibility_note')->label('Для покупателя')->wrap(), IconColumn::make('is_confirmed')->label('Проверено')->boolean(),
            IconColumn::make('accessory.is_active')->label('Опубликован')->boolean(),
        ])->headerActions([CreateAction::make()->authorize(fn () => ! $this->isReadOnly())->label('Добавить совместимый товар')->mutateDataUsing(fn (array $data) => $this->approval($data))])
            ->recordActions([EditAction::make()->authorize(fn () => ! $this->isReadOnly())->mutateDataUsing(fn (array $data) => $this->approval($data)), DeleteAction::make()->authorize(fn () => ! $this->isReadOnly())]);
    }
}

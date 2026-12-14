<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Filament\Resources\CrmCounterparties\CrmCounterpartyResource;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\CrmCounterparty;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ProductVariantSelector;
use App\Services\Shipping\EvropochtaCheckout;
use App\Support\AdminPhoneLinks;
use App\Support\VideoEmbed;
use Carbon\Carbon;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([

                // ── Левая часть: основные поля (2/3 ширины) ────────────────
                Section::make('Карточка товара')
                    ->description('Название, каталог и основная привязка. Остальные данные разнесены по вкладкам ниже.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label('Название товара')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, $set) {
                                $set('slug', Str::slug($state));
                            })
                            ->columnSpanFull(),

                        TextInput::make('slug')
                            ->label('URL (slug)')
                            ->required()
                            ->unique(ignoreRecord: true),

                        TextInput::make('h1')
                            ->label('Заголовок H1'),

                        TextInput::make('sku')
                            ->label('Артикул (SKU)'),

                        Select::make('category_id')
                            ->label('Категория')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),

                        Select::make('brand_id')
                            ->label('Бренд')
                            ->relationship('brand', 'name')
                            ->searchable()
                            ->preload(),

                        Select::make('supplier_id')
                            ->label('Поставщик')
                            // Product::supplier() is a legacy relation to a supplier user.
                            // Catalog imports store the real supplier ID from `suppliers`,
                            // so relationship() rendered a bare numeric ID and rejected it
                            // during save when a matching user did not exist.
                            ->options(fn (): array => Supplier::query()
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->searchable()
                            ->preload(),

                        Placeholder::make('supplier_contacts_summary')
                            ->label('Контакты поставщика')
                            ->content(fn (?Product $record): HtmlString => self::supplierContactsHtml($record)),
                    ]),

                Section::make('Варианты модели на сайте')
                    ->description('Автоматическая связь карточек одной серии: баки — по бренду, модели и литражу; порталы и электрокамины — по бренду, модели и характеристике «Цвет».')
                    ->columnSpanFull()
                    ->visible(fn (?Product $record): bool => in_array($record?->category?->slug, ['membrannye-baki', 'oblicovki', 'elektrokamini', 'elektrokaminy', 'portaly-dlya-elektrokaminov'], true))
                    ->schema([
                        Toggle::make('variant_selector_excluded')
                            ->label('Не показывать эту карточку среди вариантов серии')
                            ->helperText('Используйте, если система ошибочно объединила товар с другой моделью.')
                            ->default(false),

                        Placeholder::make('variant_selector_preview')
                            ->label('Связанные карточки')
                            ->content(fn (?Product $record): HtmlString => self::variantSelectorHtml($record))
                            ->columnSpanFull(),
                    ]),

                // ── Правая часть: статусы + цены (1/3 ширины) ──────────────
                Tabs::make('Разделы товара')
                    ->persistTabInQueryString('product-tab')
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Продажи и наличие')
                            ->icon('heroicon-o-banknotes')
                            ->schema([
                                Grid::make(2)
                                    ->schema([
                                        Section::make('Статусы')
                                            ->description('Видимость товара и маркетинговые метки.')
                                            ->columns(2)
                                            ->schema([
                                                Toggle::make('is_active')
                                                    ->label('Активен')
                                                    ->default(true),

                                                Toggle::make('in_stock')
                                                    ->label('В наличии')
                                                    ->default(true),

                                                Toggle::make('manual_stock_management')
                                                    ->label('Управлять наличием вручную')
                                                    ->helperText('Наличие сохраняется без ограничения 24 часа. Когда товар закончится, измените статус наличия вручную.')
                                                    ->columnSpanFull(),

                                                Select::make('availability_status')
                                                    ->label('Статус наличия')
                                                    ->options(Product::availabilityStatusOptions())
                                                    ->default(Product::AVAILABILITY_IN_STOCK)
                                                    ->required()
                                                    ->columnSpanFull(),
                                                Toggle::make('is_featured')
                                                    ->label('Хит продаж'),

                                                Toggle::make('is_new')
                                                    ->label('Новинка'),

                                                Toggle::make('is_sale')
                                                    ->label('Акция')
                                                    ->live(),

                                                // The «Распродажа» section (/rasprodazha): composition is managed here, per card.
                                                Select::make('sale_campaign')
                                                    ->label('Раздел акции')
                                                    ->options(function (?Product $record): array {
                                                        $options = [Product::SALE_CLEARANCE => 'Распродажа (/rasprodazha)'];
                                                        // A supplier campaign set by its command stays as it is.
                                                        if (filled($record?->sale_campaign) && $record->sale_campaign !== Product::SALE_CLEARANCE) {
                                                            $options[$record->sale_campaign] = 'Акция поставщика: '.$record->sale_campaign;
                                                        }

                                                        return $options;
                                                    })
                                                    ->placeholder('Без раздела')
                                                    ->helperText('«Распродажа» — карточка попадёт на страницу /rasprodazha, когда включены «Акция» и «Активен». Зачёркнутая «Старая цена» — только если была реальная прежняя розница.')
                                                    ->visible(fn (callable $get): bool => (bool) $get('is_sale'))
                                                    ->columnSpanFull(),

                                                DateTimePicker::make('sale_ends_at')
                                                    ->label('Акция до (необязательно)')
                                                    ->helperText('Для распродажи можно не указывать: позиция висит до снятия. После даты цена вернётся к «Старой цене», если она задана.')
                                                    ->visible(fn (callable $get): bool => (bool) $get('is_sale'))
                                                    ->seconds(false)
                                                    ->columnSpanFull(),

                                                Toggle::make('is_archived')
                                                    ->label('Архивный (снят с продажи)')
                                                    ->helperText('Скрыт из каталога, noindex в поиске')
                                                    ->default(false)
                                                    ->columnSpanFull(),

                                                TextInput::make('sort_order')
                                                    ->label('Сортировка')
                                                    ->numeric()
                                                    ->default(0),
                                            ]),

                                        Section::make('Цены')
                                            ->description('Цена поставщика, розничная цена и фактический остаток.')
                                            ->columns(3)
                                            ->schema([
                                                // Цена поставщика + валюта поставщика — в одной строке (2+1 колонки).
                                                // Изменение пересчитывает BYN цену в реальном времени.
                                                // При сохранении EditProduct.afterSave() сохраняет в supplier_products.
                                                TextInput::make('supplier_price_virtual')
                                                    ->label('Цена поставщика')
                                                    ->helperText(function (?Product $record): string {
                                                        if (! $record?->id) {
                                                            return '';
                                                        }
                                                        $sp = DB::table('supplier_products')
                                                            ->join('suppliers', 'suppliers.id', '=', 'supplier_products.supplier_id')
                                                            ->where('supplier_products.product_id', $record->id)
                                                            ->select('supplier_products.currency_rate', 'supplier_products.currency', 'suppliers.name as supplier_name', 'suppliers.updated_at')
                                                            ->orderByRaw("CASE WHEN supplier_products.currency != 'BYN' THEN 0 ELSE 1 END")
                                                            ->first();
                                                        if (! $sp) {
                                                            return '';
                                                        }
                                                        if ($sp->currency === 'BYN') {
                                                            return $sp->supplier_name;
                                                        }
                                                        $rate = number_format((float) $sp->currency_rate, 4, '.', ' ');
                                                        $upd = $sp->updated_at
                                                            ? Carbon::parse($sp->updated_at)->format('d.m.Y H:i')
                                                            : '—';

                                                        return "{$sp->supplier_name} · курс 1 {$sp->currency} = {$rate} BYN (обновлён {$upd})";
                                                    })
                                                    ->numeric()
                                                    ->step('0.01')
                                                    ->dehydrated(false)
                                                    ->live()
                                                    ->afterStateUpdated(function ($state, callable $get, callable $set, ?Product $record): void {
                                                        if ($state === null || $state === '' || ! $record?->id) {
                                                            return;
                                                        }
                                                        $currency = $get('supplier_currency_virtual') ?: 'BYN';
                                                        if ($currency === 'BYN') {
                                                            $set('price', round((float) $state, 2));

                                                            return;
                                                        }
                                                        $sp = DB::table('supplier_products')
                                                            ->where('product_id', $record->id)
                                                            ->where('currency', $currency)
                                                            ->first();
                                                        if ($sp && $sp->currency_rate) {
                                                            $set('price', round((float) $state * (float) $sp->currency_rate, 2));
                                                        }
                                                    })
                                                    ->visible(fn (?Product $record): bool => (bool) DB::table('supplier_products')
                                                        ->where('product_id', $record?->id ?? 0)
                                                        ->exists())
                                                    ->columnSpan(2),

                                                Select::make('supplier_currency_virtual')
                                                    ->label('Валюта поставщика')
                                                    ->options(['EUR' => 'EUR', 'USD' => 'USD', 'RUB' => 'RUB', 'BYN' => 'BYN'])
                                                    ->dehydrated(false)
                                                    ->live()
                                                    ->afterStateUpdated(function ($state, callable $get, callable $set, ?Product $record): void {
                                                        if (! $record?->id) {
                                                            return;
                                                        }
                                                        $price = (float) ($get('supplier_price_virtual') ?? 0);
                                                        if (! $price) {
                                                            return;
                                                        }
                                                        if ($state === 'BYN') {
                                                            $set('price', round($price, 2));

                                                            return;
                                                        }
                                                        $sp = DB::table('supplier_products')
                                                            ->where('product_id', $record->id)
                                                            ->where('currency', $state)
                                                            ->first();
                                                        if ($sp && $sp->currency_rate) {
                                                            $set('price', round($price * (float) $sp->currency_rate, 2));
                                                        }
                                                    })
                                                    ->visible(fn (?Product $record): bool => (bool) DB::table('supplier_products')
                                                        ->where('product_id', $record?->id ?? 0)
                                                        ->exists())
                                                    ->columnSpan(1),

                                                TextInput::make('price')
                                                    ->label('Цена на сайте')
                                                    ->required()
                                                    ->numeric()
                                                    ->prefix('BYN')
                                                    // one price everywhere: a retail price set in 1C is the price, it is changed in 1C
                                                    ->helperText(fn ($record): string => (float) $record?->onec_retail_byn > 0
                                                        ? 'Цена из 1С: '.number_format((float) $record->onec_retail_byn, 2, ',', ' ').' BYN — меняется в 1С («Установка цен» или «Цены для 1С» в номенклатуре). Здесь не изменится'.($record->onSaleNow() ? ' (сейчас действует акция).' : '.')
                                                        : 'Автоматически из цены поставщика × курс НБРБ. Можно скорректировать вручную. Если в 1С задать розницу, цена будет браться из 1С.')
                                                    ->disabled(fn ($record): bool => (float) $record?->onec_retail_byn > 0 && ! $record->onSaleNow())
                                                    ->dehydrated(fn ($record): bool => ! ((float) $record?->onec_retail_byn > 0 && ! $record->onSaleNow()))
                                                    ->default(0)
                                                    ->columnSpan(2),

                                                TextInput::make('price_old')
                                                    ->label('Старая цена')
                                                    ->numeric()
                                                    ->prefix('BYN')
                                                    ->columnSpan(1),

                                                Select::make('currency')
                                                    ->label('Валюта сайта')
                                                    ->helperText('Валюта в которой показывается цена на сайте (обычно BYN).')
                                                    ->options(['BYN' => 'BYN', 'USD' => 'USD', 'EUR' => 'EUR', 'RUB' => 'RUB'])
                                                    ->default('BYN')
                                                    ->required(),

                                                TextInput::make('stock_qty')
                                                    ->label('Кол-во на складе')
                                                    ->numeric(),

                                                TextInput::make('unit')
                                                    ->label('Ед. измерения')
                                                    ->default('шт'),

                                                TextInput::make('warranty')
                                                    ->label('Гарантия')
                                                    ->columnSpanFull(),
                                            ]),
                                    ]),

                                // ── Описание ─────────────────────────────────────────────────
                            ]),

                        Tab::make('Описание')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Section::make('Тексты карточки')
                                    ->description('Краткое описание для анонса и полный текст с преимуществами товара.')
                                    ->schema([
                                        RichEditor::make('short_description')
                                            ->label('Краткое описание')
                                            ->toolbarButtons([
                                                'bold', 'italic', 'underline',
                                                'bulletList', 'orderedList',
                                                'link',
                                                'undo', 'redo',
                                            ]),

                                        RichEditor::make('content')
                                            ->label('Полное описание')
                                            ->toolbarButtons([
                                                'bold', 'italic', 'underline',
                                                'bulletList', 'orderedList',
                                                'h2', 'h3', 'h4',
                                                'link', 'blockquote',
                                                'attachFiles',
                                                'undo', 'redo',
                                            ])
                                            ->fileAttachmentsDirectory('editor-uploads')
                                            ->fileAttachmentsDisk('public')
                                            ->fileAttachmentsVisibility('public'),

                                        Textarea::make('video_url')
                                            ->label('Видео в описании')
                                            ->rows(2)
                                            ->placeholder('https://www.youtube.com/watch?v=… или код <iframe …>')
                                            ->helperText('Ссылка YouTube, Rutube, Vimeo или код «Встроить» с YouTube — ролик появится под описанием и во вкладке «Видео».')
                                            ->dehydrateStateUsing(fn (?string $state): ?string => VideoEmbed::normalize($state)),
                                    ]),

                                // ── Фотографии ────────────────────────────────────────────────
                            ]),

                        Tab::make('Фотографии')
                            ->icon('heroicon-o-photo')
                            ->schema([
                                Section::make('Медиафайлы')
                                    ->description('Первое фото используется как основное в каталоге. Порядок можно менять перетаскиванием.')
                                    ->schema([
                                        Repeater::make('existing_images')
                                            ->label('Текущие фото (удалите строку — фото удалится)')
                                            ->schema([
                                                Placeholder::make('img_preview')
                                                    ->label('')
                                                    ->content(function ($get, $record): HtmlString {
                                                        $path = (string) ($get('path') ?? '');
                                                        if (! $path) {
                                                            return new HtmlString('<span class="text-gray-400 text-xs">нет пути</span>');
                                                        }
                                                        $url = self::resolveImageUrl($path, $record);

                                                        return new HtmlString(
                                                            '<img src="'.e($url).'" style="max-height:72px;border-radius:4px;object-fit:cover;" '
                                                            .'onerror="this.style.opacity=0.3">'
                                                        );
                                                    }),

                                                TextInput::make('path')
                                                    ->label('Путь')
                                                    ->readOnly()
                                                    ->dehydrated()
                                                    ->columnSpan(3),
                                            ])
                                            ->columns(4)
                                            ->addable(false)
                                            ->reorderable(true)
                                            ->collapsible()
                                            ->defaultItems(0),

                                        FileUpload::make('images')
                                            ->label('Загрузить новые фото')
                                            ->helperText('Новые файлы добавятся к существующим')
                                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                                            ->disk('public')
                                            ->multiple()
                                            ->reorderable()
                                            ->directory('products')
                                            ->maxFiles(20),
                                    ]),

                                // ── Характеристики ────────────────────────────────────────────
                            ]),

                        Tab::make('Размеры и графики')
                            ->icon('heroicon-o-chart-bar')
                            ->schema([
                                Placeholder::make('pump_graph_sync_status')
                                    ->label('Подбор насосов')
                                    ->content(fn (?Product $record): string => app(\App\Services\PumpGraphSync::class)->adminStatus($record)),
                                Repeater::make('drawings')
                                    ->label('Текущие файлы')
                                    ->helperText('Последний график Q–H используется в подборе. Новый график заменяет прежний; размерные чертежи не участвуют в расчёте. В названии графика укажите «График Q–H».')
                                    ->schema([
                                        TextInput::make('label')->label('Название')->required()->maxLength(200),
                                        TextInput::make('url')->label('Ссылка на файл')->required()->maxLength(2048),
                                    ])->columns(2)->defaultItems(0)->addActionLabel('Добавить ссылку'),
                                FileUpload::make('new_pump_graphs')
                                    ->label('Загрузить новый график')
                                    ->helperText('Файл добавится после сохранения. Распознаются читаемые шкалы Q в м³/ч и H в метрах; неподдерживаемые изображения останутся на проверке.')
                                    ->disk('public')->directory('pump-graphs')->multiple()->maxFiles(3)->maxSize(20480)
                                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp']),
                            ]),

                        Tab::make('Характеристики')
                            ->icon('heroicon-o-adjustments-horizontal')
                            ->schema([
                                Section::make('Технические данные')
                                    ->description('Структурированные параметры для фильтров, сравнения и карточки товара.')
                                    ->schema([
                                        Repeater::make('specs')
                                            ->label('Технические характеристики')
                                            ->schema([
                                                TextInput::make('key')
                                                    ->label('Название')
                                                    ->required(),
                                                TextInput::make('value')
                                                    ->label('Значение')
                                                    ->required(),
                                                TextInput::make('unit')
                                                    ->label('Единица (кВт, м²)'),
                                            ])
                                            ->columns(3)
                                            ->addActionLabel('Добавить характеристику')
                                            ->collapsible()
                                            ->defaultItems(0),
                                    ]),

                                // ── Дополнительно ─────────────────────────────────────────────
                                Section::make('Габариты посылки для Европочты')
                                    ->description('Укажите вес и размеры одной товарной единицы в готовой к отправке упаковке. Для витрины подходят стандартные посылки до '.EvropochtaCheckout::MAX_CHECKOUT_WEIGHT.' кг.')
                                    ->columnSpanFull()
                                    ->columns(4)
                                    ->schema([
                                        TextInput::make('shipping_parcel.weight')->label('Вес, кг')
                                            ->numeric()->minValue(0.01)->maxValue(50)->step(0.01),
                                        TextInput::make('shipping_parcel.length')->label('Длина, см')
                                            ->numeric()->minValue(0.01)->maxValue(250)->step(0.01),
                                        TextInput::make('shipping_parcel.width')->label('Ширина, см')
                                            ->numeric()->minValue(0.01)->maxValue(250)->step(0.01),
                                        TextInput::make('shipping_parcel.height')->label('Высота, см')
                                            ->numeric()->minValue(0.01)->maxValue(250)->step(0.01),
                                    ]),

                                Section::make('Дополнительно')
                                    ->columnSpanFull()
                                    ->columns(3)
                                    ->collapsed()
                                    ->schema([
                                        TextInput::make('weight')
                                            ->label('Вес (кг)')
                                            ->numeric(),

                                    ]),

                                // ── SEO ───────────────────────────────────────────────────────
                            ]),

                        Tab::make('Промо и сервис')
                            ->icon('heroicon-o-megaphone')
                            ->schema([
                                Section::make('Промо, сервис и документы')
                                    ->description('Акценты в карточке, сервисная информация и файлы для покупателя.')
                                    ->columns(2)
                                    ->schema([
                                        Repeater::make('promo_flags')
                                            ->label('Промо-флаги')
                                            ->helperText('Показываются рядом с ценой на карточке товара.')
                                            ->schema([
                                                TextInput::make('key')
                                                    ->label('Код')
                                                    ->helperText('Например: chimney_gift, free_delivery, warranty')
                                                    ->required(),
                                                TextInput::make('label')
                                                    ->label('Текст')
                                                    ->required(),
                                            ])
                                            ->columns(2)
                                            ->addActionLabel('Добавить флаг')
                                            ->defaultItems(0),

                                        KeyValue::make('service_info')
                                            ->label('Вкладка "Сервис"')
                                            ->keyLabel('Поле')
                                            ->valueLabel('Значение')
                                            ->addActionLabel('Добавить строку'),

                                        Repeater::make('documents')
                                            ->label('Документы')
                                            ->schema([
                                                TextInput::make('label')
                                                    ->label('Название')
                                                    ->required(),
                                                TextInput::make('url')
                                                    ->label('URL')
                                                    ->url()
                                                    ->required(),
                                            ])
                                            ->columns(2)
                                            ->addActionLabel('Добавить документ')
                                            ->defaultItems(0)
                                            ->columnSpanFull(),
                                    ]),
                            ]),

                        Tab::make('SEO')
                            ->icon('heroicon-o-magnifying-glass')
                            ->schema([
                                Section::make('Поисковое представление')
                                    ->description('Заголовок и описание для поисковых систем. Пустые поля можно заполнять из данных товара автоматически.')
                                    ->schema([
                                        TextInput::make('meta_title')
                                            ->label('Meta Title')
                                            ->columnSpanFull(),

                                        Textarea::make('meta_keywords')
                                            ->label('Meta Keywords')
                                            ->rows(2)
                                            ->columnSpanFull(),

                                        Textarea::make('meta_description')
                                            ->label('Meta Description')
                                            ->rows(3)
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function supplierContactsHtml(?Product $product): HtmlString
    {
        if (! $product?->exists) {
            return new HtmlString('<span style="color:#9ca3af">Контакты появятся после сохранения товара.</span>');
        }

        $suppliers = $product->operationalSuppliers()
            ->filter(fn (Supplier $supplier): bool => $supplier->code !== 'manual-source')
            ->values();

        if ($suppliers->isEmpty()) {
            return new HtmlString(
                '<div style="padding:12px 14px;border:1px dashed #4b5563;border-radius:10px;color:#9ca3af">'
                .'Поставщик ещё не привязан. Выберите его слева или свяжите товар через обмен 1С.'
                .'</div>',
            );
        }

        $cards = $suppliers->map(function (Supplier $supplier): string {
            $counterparty = self::findSupplierCounterparty($supplier);
            $contacts = self::supplierContactLines($supplier, $counterparty);
            $supplierUrl = e(SupplierResource::getUrl('edit', ['record' => $supplier], panel: 'admin'));
            $crmUrl = $counterparty
                ? e(CrmCounterpartyResource::getUrl('edit', ['record' => $counterparty], panel: 'admin'))
                : null;

            $links = '<a href="'.$supplierUrl.'" style="color:#60a5fa;text-decoration:none">Поставщик</a>';
            if ($crmUrl) {
                $links .= '<span style="color:#6b7280"> · </span><a href="'.$crmUrl.'" style="color:#60a5fa;text-decoration:none">CRM</a>';
            }

            $body = $contacts === []
                ? '<div style="margin-top:7px;color:#f59e0b;font-size:12px">Телефон и e-mail пока не заполнены</div>'
                : '<div style="display:grid;gap:6px;margin-top:8px">'.implode('', $contacts).'</div>';

            return '<div style="padding:12px 14px;border:1px solid #374151;border-radius:10px;background:rgba(31,41,55,.35)">'
                .'<div style="display:flex;align-items:center;justify-content:space-between;gap:12px">'
                .'<strong style="color:#f3f4f6">'.e($supplier->name).'</strong>'
                .'<span style="font-size:11px;white-space:nowrap">'.$links.'</span>'
                .'</div>'.$body.'</div>';
        })->implode('<div style="height:8px"></div>');

        return new HtmlString($cards);
    }

    public static function variantSelectorHtml(?Product $record): HtmlString
    {
        if (! $record?->exists) {
            return new HtmlString('<span style="color:#9ca3af">Сохраните товар, чтобы увидеть варианты.</span>');
        }

        $selector = app(ProductVariantSelector::class)->forAdmin($record);
        if (! $selector) {
            return new HtmlString('<span style="color:#9ca3af">Другие карточки этой серии пока не найдены.</span>');
        }

        $html = '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;">';
        foreach ($selector['variants'] as $variant) {
            /** @var Product $variantProduct */
            $variantProduct = $variant['product'];
            $border = $variant['is_current'] ? '#f59e0b' : '#3f3f46';
            $status = $variant['is_excluded']
                ? 'Исключён из выбора'
                : ($variantProduct->is_active && ! $variantProduct->is_archived ? $variant['availability_label'] : 'Карточка выключена');
            $statusColor = $variant['is_excluded'] ? '#f87171' : '#a1a1aa';
            $url = ProductResource::getUrl('edit', ['record' => $variantProduct]);

            $html .= '<a href="'.e($url).'" style="display:block;padding:12px;border:1px solid '.$border.';border-radius:9px;text-decoration:none;">'
                .'<div style="display:flex;justify-content:space-between;gap:8px;align-items:center;">'
                .'<strong style="color:#fbbf24;font-size:14px;">'.e($variant['label']).'</strong>'
                .($variant['is_current'] ? '<span style="font-size:11px;color:#fbbf24;">текущая</span>' : '')
                .'</div>'
                .'<div style="margin-top:5px;color:#e4e4e7;font-size:13px;line-height:1.35;">'.e($variantProduct->name).'</div>'
                .'<div style="margin-top:7px;color:'.$statusColor.';font-size:12px;">'.e($status).' · '.e(number_format((float) $variantProduct->price, 2, '.', ' ')).' BYN</div>'
                .'</a>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    private static function findSupplierCounterparty(Supplier $supplier): ?CrmCounterparty
    {
        if ($supplier->crmCounterparty) {
            return $supplier->crmCounterparty->loadMissing([
                'contactPoints' => fn ($query) => $query->where('is_active', true)->orderByDesc('is_primary'),
                'contactPoints.contact',
            ]);
        }

        return CrmCounterparty::query()
            ->with([
                'contactPoints' => fn ($query) => $query->where('is_active', true)->orderByDesc('is_primary'),
                'contactPoints.contact',
            ])
            ->where(function ($query) use ($supplier): void {
                $query
                    ->where('name', $supplier->name)
                    ->orWhere('public_name', $supplier->name)
                    ->orWhere('legal_name', $supplier->name);
            })
            ->first();
    }

    /** @return array<int, string> */
    private static function supplierContactLines(Supplier $supplier, ?CrmCounterparty $counterparty): array
    {
        $items = collect();

        if ($counterparty) {
            foreach ($counterparty->contactPoints as $point) {
                if (! in_array($point->type, ['phone', 'email'], true) || blank($point->value)) {
                    continue;
                }

                $items->push([
                    'type' => $point->type,
                    'value' => trim((string) $point->value),
                    'label' => collect([
                        $point->contact?->full_name,
                        $point->contact?->position,
                        $point->label,
                    ])->filter()->unique()->join(' · '),
                ]);
            }
        }

        $rawContact = (string) $supplier->contact;
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $rawContact, $emails);
        preg_match_all('/(?<!\w)(?:\+?\d[\d\s().\-]{5,}\d)(?!\w)/u', preg_replace('/https?:\/\/\S+/iu', '', $rawContact) ?? '', $phones);

        foreach ($phones[0] ?? [] as $phone) {
            $items->push(['type' => 'phone', 'value' => trim($phone), 'label' => 'Из карточки поставщика']);
        }
        foreach ($emails[0] ?? [] as $email) {
            $items->push(['type' => 'email', 'value' => trim($email), 'label' => 'Из карточки поставщика']);
        }

        return $items
            ->unique(fn (array $item): string => $item['type'].'|'.mb_strtolower($item['value']))
            ->map(function (array $item): string {
                $isPhone = $item['type'] === 'phone';
                $phoneLinks = $isPhone ? AdminPhoneLinks::render($item['value'])?->toHtml() : null;
                $href = 'mailto:'.$item['value'];
                $icon = $isPhone ? '☎' : '✉';
                $label = $item['label'] !== ''
                    ? '<span style="color:#9ca3af;font-size:11px">'.e($item['label']).'</span>'
                    : '';

                return '<div style="display:flex;align-items:center;gap:8px;min-width:0">'
                    .'<span aria-hidden="true" style="color:#f59e0b">'.$icon.'</span>'
                    .($phoneLinks ?: '<a href="'.e($href).'" style="color:#e5e7eb;font-weight:600;text-decoration:none">'.e($item['value']).'</a>')
                    .$label.'</div>';
            })
            ->values()
            ->all();
    }

    /**
     * Строит URL для предпросмотра изображения в форме.
     * Поддерживает пути из kotlov.by и локально загруженные файлы.
     */
    private static function resolveImageUrl(string $path, ?object $record = null): string
    {
        // Загружено через FileUpload → public storage
        if (str_starts_with($path, 'products/')) {
            return asset('storage/'.$path);
        }

        // img/products/... → public path
        if (str_starts_with($path, 'img/') || str_starts_with($path, '/img/')) {
            return '/'.ltrim($path, '/');
        }

        // product/000/000065/file.jpg
        if (str_starts_with($path, 'product/')) {
            return '/proxy-image/'.$path;
        }

        // 000/000065/file.jpg (два слеша)
        if (substr_count($path, '/') >= 2) {
            return '/proxy-image/product/'.$path;
        }

        // Просто имя файла — используем Product::imageUrl(), потому что legacy путь
        // зависит от SKU/ID и не должен собираться здесь наугад.
        if ($record && method_exists($record, 'imageUrl')) {
            $images = $record->images;
            if (is_string($images)) {
                $images = json_decode($images, true) ?: [];
            }

            $index = array_search($path, (array) $images, true);

            return $record->imageUrl($index === false ? 0 : $index);
        }

        return asset('img/products/product-placeholder.jpg');
    }
}

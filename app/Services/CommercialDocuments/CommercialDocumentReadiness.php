<?php

namespace App\Services\CommercialDocuments;

use App\Models\CommercialDocument;
use App\Services\OfficeAssistant\SupplierQuoteReview;

class CommercialDocumentReadiness
{
    public function __construct(private readonly CommercialOfferCopilotService $pricing) {}

    /** @return list<string> */
    public function issues(CommercialDocument $document): array
    {
        return $this->assessment($document)['issues'];
    }

    /** @return list<string> */
    public function warnings(CommercialDocument $document): array
    {
        return $this->assessment($document)['warnings'];
    }

    /** @return array{issues: list<string>, warnings: list<string>} */
    public function assessment(CommercialDocument $document): array
    {
        $issues = app(SupplierQuoteReview::class)->documentIssues($document);
        $warnings = [];
        $isOrganization = filled($document->client_company)
            || filled($document->client_legal_name)
            || filled($document->client_unp);

        if (! $document->retail_quick && ! $document->crm_counterparty_id) {
            $issues[] = 'клиент не связан с карточкой CRM';
        }
        if ($isOrganization && blank($document->client_legal_name) && blank($document->client_company)) {
            $issues[] = 'не указано юридическое название покупателя';
        }
        if ($isOrganization && blank($document->client_unp)) {
            $issues[] = 'не указан УНП / ИНН покупателя';
        }
        if ($isOrganization && blank($document->client_address)) {
            $issues[] = 'не указан юридический адрес покупателя';
        }
        if (! filter_var((string) $document->client_email, FILTER_VALIDATE_EMAIL)) {
            $issues[] = 'не указан корректный email получателя';
        }
        if ($document->items()->count() === 0) {
            $issues[] = 'в документе нет товаров или услуг';
        }
        if ($document->type === 'invoice'
            && $document->order
            && $document->order->items()->whereNull('fulfillment_confirmed_at')->exists()) {
            $issues[] = 'менеджер не подтвердил наличие и способ исполнения всех позиций заказа';
        }
        $quantityField = $document->calculation_method === InvoiceCalculator::METHOD ? 'accounting_quantity' : 'quantity';
        $priceField = $document->calculation_method === InvoiceCalculator::METHOD ? 'net_unit_price' : 'unit_price';
        if ($document->items()->where(fn ($query) => $query
            ->whereNull($quantityField)->orWhere($quantityField, '<=', 0)
            ->orWhereNull($priceField)->orWhere($priceField, '<=', 0))->exists()) {
            $issues[] = 'есть позиции без количества или цены';
        }
        $document->loadMissing('items.product');
        foreach ($document->retail_quick ? [] : $document->items as $item) {
            if (! $item->product) {
                // A line typed by hand (the item is not on the site yet): allowed, but nobody checked its purchase price.
                $warnings[] = 'позиция вне каталога, закупка не проверена: '.$item->name;

                continue;
            }

            if ($item->product->requires_price_confirmation) {
                if ($document->type === 'quote' || $document->allow_unconfirmed_purchase_price) {
                    $warnings[] = 'нет подтверждённой входной цены: '.$item->name;
                } else {
                    $issues[] = 'нужно подтвердить актуальность цены: '.$item->name;
                }

                continue;
            }

            $quantity = max(0.001, (float) $item->quantity);
            $netUnitPrice = round((float) $item->line_total / $quantity, 2);
            $pricing = $this->pricing->pricing((int) $item->product_id, $netUnitPrice);
            if ($pricing['purchase_price'] === null) {
                if ($document->type === 'quote' || $document->allow_unconfirmed_purchase_price) {
                    $warnings[] = 'нет подтверждённой входной цены: '.$item->name;
                } else {
                    $issues[] = 'не удалось проверить закупочную цену и маржу: '.$item->name;
                }

                continue;
            }

            if ((float) $pricing['margin_percent'] < (float) $pricing['minimum_margin_percent']) {
                $issues[] = 'маржа ниже допустимой: '.$item->name
                    .' ('.number_format((float) $pricing['margin_percent'], 1, ',', ' ').'%)';
            }
        }
        if (blank($document->payment_terms)) {
            $issues[] = 'не заполнены условия оплаты';
        }
        if (blank($document->delivery_terms)) {
            $issues[] = 'не заполнены условия поставки';
        }
        if ($document->valid_until?->isPast()) {
            $issues[] = 'срок действия документа уже истёк';
        }
        if (! $document->retail_quick && $document->allow_unconfirmed_purchase_price && $warnings === []) {
            $warnings[] = 'КП создано без обязательного подтверждения входной цены';
        }

        return [
            'issues' => array_values(array_unique($issues)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    public function summary(CommercialDocument $document): string
    {
        $issues = $this->issues($document);

        return $issues === []
            ? 'Готов к отправке'
            : 'Нужно исправить: '.implode('; ', $issues);
    }
}

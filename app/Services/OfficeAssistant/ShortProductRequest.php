<?php

namespace App\Services\OfficeAssistant;

/** Literal one-product request, not a SKU resolver or evidence of stock/compatibility. */
final class ShortProductRequest
{
    public function inspect(string $newText): ?array
    {
        $text = trim(str_replace("\u{00A0}", ' ', $newText));
        $text = preg_split('/(?:^|\R)\s*(?:С\s+уважением|Best\s+regards|--\s*$)/imu', $text)[0];
        $text = preg_replace('/^(?:Здравствуйте|Добрый\s+день|Доброе\s+утро|Добрый\s+вечер)[!,.\s]*/iu', '', trim($text));
        $text = preg_replace('/^(?:прошу|просим)\s+рассмотреть\s+возможность\s+поставки(?:\s+в\s+адрес\s+[^:\r\n]{1,120})?\s*:\s*/iu', '', $text);
        if (mb_strlen($text) > 400 || preg_match('/прайс|price\s*list|остатк|рассылк|предлагаем|акци|скидк|сотруднич|дилер|в\s+наличии|отписаться|BYN|RUB|EUR|USD|цена|стоимость|УНП|IBAN|БИК|телефон|https?:|@|\+\d/iu', $text)) {
            return null;
        }
        if (! preg_match('/^(?:-\h*)?(?<name>(?:реле\s+потока|насос[\pL]*|клапан[\pL]*|затвор[\pL]*|кран[\pL]*|фильтр[\pL]*)\b[\pL\pN ._\/()"−-]{0,240}?)\s*(?:в\s+количестве\s*|[—–:;,-]|\R\s*(?:количество\s*:)?\s*)?\s*(?<quantity>\d+(?:[.,]\d+)?)\s*(?:шт\.?|штук[аи]?|pcs)\s*[.!?]?\s*$/iuD', trim($text), $m)) {
            return null;
        }
        $quantity = (float) str_replace(',', '.', $m['quantity']);
        if ($quantity <= 0 || $quantity > 100000 || floor($quantity) !== $quantity) {
            return null;
        }
        $name = preg_replace('/^[\s—–-]+|[\s—–-]+$/u', '', preg_replace('/\s+/u', ' ', $m['name']));
        $detail = preg_match('/^реле\s+потока\b/iu', $name)
            ? 'полный артикул и размер/тип присоединения'
            : 'полный артикул и точное исполнение';

        return ['name' => $name, 'quantity' => $quantity,
            'question' => 'Для подбора '.$quantity.' шт. «'.$name.'» уточните '.$detail.' (либо пришлите фото маркировки), чтобы выбрать подходящий вариант.'];
    }
}

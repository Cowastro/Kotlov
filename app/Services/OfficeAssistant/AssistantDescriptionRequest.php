<?php

namespace App\Services\OfficeAssistant;

/** A bounded, literal RFQ extractor. It never resolves products, suppliers or prices. */
final class AssistantDescriptionRequest
{
    public function analyse(array $sources): array
    {
        $documents = [];
        $specifications = [];
        foreach ($sources['attachments'] as $file) {
            $text = $file['text'];
            // Filename is only a label, never evidence of a document's purpose.
            $details = preg_match('/УНП\s*[:№]?\s*\d{9}\b/iu', $text)
                && preg_match('/(?:р\s*\/\s*с|IBAN|расч[её]тный\s+сч[её]т|БИК|банк)/iu', $text)
                && preg_match('/(?:юр\S*\s*адрес|юридическ|почтовый\s+адрес|директор)/iu', $text);
            $hasGoods = preg_match('/\b(?:DN|Ду|PN)\s*\d+|\d+\s*(?:штук[аи]?|шт\.?)(?![\pL])|технические\s+характеристики|материал\s+седл|количеств|артикул|спецификаци|перечень\s+товар/iu', $text);
            $role = $details && ! $hasGoods ? 'buyer_details' : ($details ? 'mixed_requires_review' : 'specification_requires_review');
            $documents[] = ['name' => $file['name'], 'role' => $role];
            if ($role !== 'buyer_details') {
                $specifications[] = $file;
            }
        }
        $request = $this->extract($sources['body']);
        $issues = $request['issues'];
        foreach ($specifications as $file) {
            // Do not guess whether a differing attachment overrides or supplements the email.
            $attached = $this->extract($file['text']);
            if ($this->normalise($file['text']) !== $this->normalise($sources['body'])) {
                if ($request['quantity'] && $attached['quantity'] && $request['quantity'] !== $attached['quantity']) {
                    $issues[] = 'Уточните количество: в письме '.$request['quantity'].' шт., во вложении «'.$file['name'].'» — '.$attached['quantity'].' шт.';
                }
                foreach ($this->conflicts($sources['body'], $file['text']) as $conflict) {
                    $issues[] = 'Вложение «'.$file['name'].'»: '.$conflict;
                }
                $issues[] = 'Сверьте товар и требования письма с вложением «'.$file['name'].'»: содержание различается. Уточните, какие условия действуют; вложение не включено в запрос поставщику.';
            }
        }

        return ['request' => $request, 'documents' => $documents, 'issues' => array_values(array_unique($issues))];
    }

    private function conflicts(string $body, string $attachment): array
    {
        $questions = [];
        foreach ([
            'Диаметр DN' => '/\bDN\s*\d+/iu',
            'Давление PN' => '/\bPN\s*\d+/iu',
            'Материал уплотнения' => '/\b(?:PTFE|EPDM|NBR|FKM|FPM)\b/iu',
            'Температурные условия' => '/[+−-]?\d+\s*°\s*[CС]/iu',
            'Действие пневмопривода' => '/(?:двойного|одинарного)\s+действия/iu',
        ] as $label => $pattern) {
            preg_match_all($pattern, $body, $left);
            preg_match_all($pattern, $attachment, $right);
            $a = array_values(array_unique(array_map($this->normalise(...), $left[0])));
            $b = array_values(array_unique(array_map($this->normalise(...), $right[0])));
            sort($a);
            sort($b);
            if ($a && $b && $a !== $b) {
                $questions[] = $label.': в письме «'.implode(', ', $a).'», во вложении «'.implode(', ', $b).'». Уточните действующее требование.';
            }
        }

        return $questions;
    }

    private function normalise(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
    }

    private function extract(string $text): array
    {
        $text = str_replace("\u{00A0}", ' ', $text);
        // Forwarded/quoted messages and signatures are not a second order or requirements.
        $text = preg_split('/(?:Номер\s+для\s+связи|Контактный\s+телефон|С\s+уважением|(?:^|\n)\s*(?:От:|From:|>|--\s*$))/imu', $text)[0];
        preg_match_all('/(?<![+−.,\pL\pN—–-])([0-9]+(?:[.,][0-9]+)?)\s*(?:штук[аи]?|шт\.?)(?![\pL])/iu', $text, $quantities, PREG_OFFSET_CAPTURE);
        $issues = [];
        $quantity = null;
        $description = '';
        if (count($quantities[0]) !== 1) {
            $issues[] = 'Уточните количество каждой позиции: нужно одно явное количество в штуках для одного товара. Несколько позиций требуют раздельной проверки.';
        } else {
            $quantity = (float) str_replace(',', '.', $quantities[1][0][0]);
            if ($quantity <= 0 || $quantity > 100000 || floor($quantity) !== $quantity) {
                $issues[] = 'Уточните количество: требуется положительное целое число штук.';
            }
            $offset = $quantities[0][0][1];
            $before = trim(substr($text, 0, $offset));
            if (preg_match('/(?:(?<![\pL\pN])\d+\s*(?:до|или|[-—–])|(?<!\pL)(?:около|примерно|не\s+менее|не\s+более|от|до))\s*$/iu', $before)) {
                $issues[] = 'Уточните точное количество: диапазон или ориентировочное число не заменяется одним значением.';
            }
            $after = preg_replace('/^[\s:—–-]+/u', '', substr($text, $offset + strlen($quantities[0][0][0])));
            // Supported literal forms: "предложение на 12 штук: <товар>" or "<товар> — 12 шт.\nТребования: ...".
            if (preg_match('/(?:предложени[ея]|просим|требуется|нужно|запрос).*$/isu', $before)) {
                $description = $after;
            } else {
                $before = preg_replace('/^(?:здравствуйте[!,.]?|добрый\s+день[!,.]?)\s*/iu', '', $before);
                $description = preg_replace('/[\s:—–-]+$/u', '', $before)."\n".$after;
            }
        }
        $parts = preg_split('/(?:Технические\s+характеристики|Требования|Условия\s+(?:работы|эксплуатации))\s*:/iu', $description, 2);
        $name = trim($parts[0] ?? '');
        $requirements = trim($parts[1] ?? '');
        if (mb_strlen($name) < 6 || mb_strlen($name) > 500 || ! preg_match('/\pL{3}/u', $name) || preg_match('/(?:артикул|SKU)\s*[:№]/iu', $name)) {
            $issues[] = 'Уточните наименование товара и модель: из письма нельзя выделить одно однозначное описание без артикула.';
        }
        if ($requirements === '' && preg_match('/(?:\b(?:DN|PN)\s*\d+|\d+\s*(?:°\s*[CС]|бар|мм|кВт)\b)/iu', $name)) {
            $requirements = $name; // Literal inline requirements; no inferred specification.
        }
        if ($requirements === '') {
            $issues[] = 'Уточните технические требования и условия применения товара.';
        }
        // Never include buyer/contact/banking data in a supplier inquiry, even in a mixed source.
        if (preg_match('/https?:\/\/|[\w.+-]+@[\w.-]+\.|УНП|IBAN|БИК|р\s*\/\s*с|реквизит|телефон|\+\d[\d ()-]{8,}/iu', $name."\n".$requirements)) {
            $issues[] = 'Отделите реквизиты покупателя и контактные данные от описания товара. Они не должны попадать поставщику.';
        }
        if (mb_strlen($requirements) > 10000) {
            $issues[] = 'Сократите и проверьте технические требования: превышен размер безопасного черновика.';
        }

        return ['name' => $name, 'quantity' => $quantity, 'requirements' => $requirements, 'issues' => $issues];
    }

    public function draft(array $request, int $threadId, int $caseId, int $version): array
    {
        return [
            'mode' => 'description_only', 'supplier_id' => null, 'recipient' => null,
            'subject' => 'Запрос по заявке №'.$threadId.' [VA-'.$caseId.'-'.$version.']',
            'body' => "Здравствуйте! Просим подготовить предложение:\n".$request['name'].' — '.$request['quantity']." шт.\nТехнические требования:\n".$request['requirements']."\n\nПросим сообщить цену, валюту и НДС, наличие, доступное количество и срок поставки. Просим письменно подтвердить пригодность предложенного товара для всех указанных условий эксплуатации и соответствие каждому требованию. Укажите точную модель и артикул предлагаемого товара. Любые отклонения и замены укажите отдельно; они требуют согласования.",
            'requested_description' => array_intersect_key($request, array_flip(['name', 'quantity', 'requirements'])),
            'requested_lines' => [],
            'required_review' => ['Выбрать и подтвердить поставщика и получателя', 'Проверить технические требования; пригодность товара пока не подтверждена'],
        ];
    }
}

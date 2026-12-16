<?php

namespace Tests\Unit;

use App\Services\ProductLabels\LabelParties;
use DomainException;
use PHPUnit\Framework\TestCase;

final class LabelPartiesTest extends TestCase
{
    public function test_only_bound_piece_uses_current_contacts_and_mismatches_fail_closed(): void
    {
        $service = new LabelParties;
        $zero = '00000000-0000-0000-0000-000000000000';
        $p = ['item' => 'I', 'line' => '1', 'article' => 'A', 'code' => '123', 'name' => 'part', 'maker' => 'M', 'country' => 'C',
            'org' => 'O', 'factory' => 'F', 'seller' => 'S', 'inn' => '01', 'unp' => '02', 'source' => 'https://example.test', 'purpose' => 'test', 'warranty' => '1'];
        $line = ['line_key' => '1', 'item_key' => 'I', 'article' => 'A', 'name' => 'part', 'barcode' => ['code' => '123'],
            'characteristic_key' => $zero, 'package_key' => $zero, 'marking' => ['document' => 'test', 'confirmed' => false,
                'fields' => ['manufacturer' => 'maker', 'importer' => 'business', 'country' => 'country']]];
        $item = ['Производитель_Key' => 'M', 'СтранаПроисхождения_Key' => 'C', 'ПроизводительИмпортерКонтрагент_Key' => 'S'];
        $contacts = [['Тип' => 'Адрес', 'Представление' => 'street'], ['Тип' => 'Телефон', 'Представление' => '123']];
        $rows = fn ($key) => [['Ref_Key' => ['label_party_factory' => 'F', 'label_party_seller' => 'S', 'label_party_org' => 'O'][$key],
            'DeletionMark' => false, 'ИНН' => $key === 'label_party_factory' ? '01' : '02', 'НаименованиеПолное' => 'business', 'КонтактнаяИнформация' => $contacts]];
        $out = $service->supplement($p, $line, $item, 'O', $rows);
        self::assertTrue($out['marking']['confirmed']);
        self::assertSame('123', $out['marking']['fields']['importer_contacts']);
        foreach (['line_key' => '2', 'item_key' => 'J', 'package_key' => 'other', 'characteristic_key' => 'other', 'article' => 'B', 'barcode' => null] as $k => $v) {
            $other = [$k => $v] + $line;
            self::assertSame($other, $service->supplement($p, $other, $item, 'O', $rows));
        }
        self::assertSame(['label_items' => 'x'], $service->queries(['label_items' => 'x', 'label_party_org' => 'old'], null));
        $this->expectException(DomainException::class);
        $service->supplement($p, $line, $item, 'O', fn ($key) => array_merge($rows($key), $rows($key)));
    }

    public function test_shipments_select_independent_bindings_and_reject_duplicates(): void
    {
        $service = new LabelParties;
        $first = ['line' => '1', 'item' => 'A', 'document' => 'D', 'factory' => 'F', 'seller' => 'S', 'org' => 'O', 'inn' => '01', 'unp' => '02', 'source' => 'https://example.test', 'code' => '123'];
        $second = ['line' => '2', 'item' => 'B', 'code' => '456'] + $first;
        $third = ['line' => '3', 'item' => 'C', 'code' => '789'] + $first;
        $profile = $first + ['additional_lines' => [$third, $second]];
        self::assertSame($first, $service->forLine($profile, ['line_key' => '1', 'item_key' => 'A']));
        self::assertSame($second, $service->forLine($profile, ['line_key' => '2', 'item_key' => 'B']));
        self::assertSame($third, $service->forLine($profile, ['line_key' => '3', 'item_key' => 'C']));
        self::assertNull($service->forLine($profile, ['line_key' => '2', 'item_key' => 'C']));
        self::assertNull($service->forLine($first, ['line_key' => '3', 'item_key' => 'C']));
        $profile['additional_lines'][] = $second;
        $this->expectException(DomainException::class);
        $service->forLine($profile, ['line_key' => '2', 'item_key' => 'B']);
    }
}

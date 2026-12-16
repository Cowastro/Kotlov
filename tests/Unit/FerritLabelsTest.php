<?php

namespace Tests\Unit;

use App\Services\ProductLabels\FerritLabels;
use DomainException;
use PHPUnit\Framework\TestCase;

final class FerritLabelsTest extends TestCase
{
    private function item(): array
    {
        return ['Parent_Key' => FerritLabels::GROUP, 'Артикул' => 'TS.FRT.T87.0150.66144',
            'Description' => 'Тройник 87* ТРМ(М)-Р 430-0.5 D150',
            'НаименованиеПолное' => 'Тройник 87* ТРМ(М)-Р 430-0.5 D150 (для тех. установок), РФ'];
    }

    public function test_keeps_exact_variant_and_seller_warranty(): void
    {
        $text = (new FerritLabels)->texts($this->item());
        self::assertSame('Тройник 87° ТРМ(М)-Р', $text['title']);
        self::assertStringContainsString('430-0.5 D150', $text['spec']);
        self::assertSame('12 мес. (продавец)', $text['warranty']);
    }

    public function test_excludes_missing_articles_other_brands_groups_and_mixed_steel(): void
    {
        foreach ([['Артикул' => ''], ['Артикул' => 'GS.430'], ['Parent_Key' => 'other'],
            ['НаименованиеПолное' => 'Труба 304-0.8/430 D150, РФ'], ['Description' => 'Труба 304/430']] as $change) {
            try {
                (new FerritLabels)->texts($change + $this->item());
                self::fail('Unexpected candidate');
            } catch (DomainException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_diameters_are_not_grades(): void
    {
        foreach (['D310', 'D250/310', 'd310Э'] as $diameter) {
            $name = 'Труба 430-0.8/430 '.$diameter;
            $text = (new FerritLabels)->texts(['Description' => $name, 'НаименованиеПолное' => $name.', РФ'] + $this->item());
            self::assertStringContainsString($diameter, $text['spec']);
        }
        $this->expectException(DomainException::class);
        (new FerritLabels)->texts(['НаименованиеПолное' => 'Труба 310-0.8/430 D310, РФ'] + $this->item());
    }

    public function test_draft_requires_exact_current_unit_code(): void
    {
        $service = new \App\Services\ProductLabels\LabelParties;
        $zero = '00000000-0000-0000-0000-000000000000';
        $p = ['await_exact_barcode' => true, 'code' => '', 'item' => 'item'];
        $line = ['item_key' => 'item', 'package_key' => $zero, 'characteristic_key' => $zero];
        $b = ['origin' => 'onec_exact', 'code' => '4006381333931', 'type' => 'EAN13'] + $line;
        self::assertNull($service->resolved($p, $line));
        foreach (['code' => '4006381333930', 'item_key' => 'other', 'package_key' => 'box', 'characteristic_key' => 'other', 'origin' => 'inherited', 'type' => ''] as $key => $wrong) {
            self::assertNull($service->resolved($p, $line + ['barcode' => [$key => $wrong] + $b]));
        }
        self::assertSame($b['code'], $service->resolved($p, $line + ['barcode' => $b])['code']);
    }
}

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
}

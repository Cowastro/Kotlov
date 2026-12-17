<?php

namespace Tests\Unit;

use App\Services\ProductLabels\LabelLibrary;
use PHPUnit\Framework\TestCase;

final class LabelLibraryTest extends TestCase
{
    public function test_ferrit_seller_default_does_not_depend_on_gauge_or_match_a_diameter(): void
    {
        $service = new LabelLibrary;
        foreach (['430-0.5', 'AISI 430 0,8', 'Феррит 430 1 мм', '430-0.5/430 D150/210'] as $name) {
            self::assertTrue($service->ferrit(['name' => $name, 'article' => 'TS.FRT.TEST']));
        }
        foreach (['304/430', 'D430', '1430', 'AISI 304'] as $name) {
            self::assertFalse($service->ferrit(['name' => $name, 'article' => 'TS.FRT.TEST']));
        }
        self::assertFalse($service->ferrit(['name' => '430-0.5', 'article' => 'OTHER']));
    }
}

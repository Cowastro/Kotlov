<?php

namespace Tests\Unit;

use App\Services\PumpDutyPoint;
use PHPUnit\Framework\TestCase;

class PumpDutyPointTest extends TestCase
{
    public function test_digitization_precision_is_not_a_pump_tolerance_or_automatic_pass(): void
    {
        foreach ([62.4, 62, 61.6] as $head) {
            $result = PumpDutyPoint::evaluate([[0, 70], [18, $head]], 18, 62, .5);
            $this->assertSame('unknown', $result['status']);
            $this->assertTrue($result['uncertain']);
            $this->assertSame(.5, $result['uncertainty']);
        }
        $this->assertSame('passes', PumpDutyPoint::evaluate([[0, 70], [18, 63]], 18, 62, .5)['status']);
        $this->assertSame('insufficient', PumpDutyPoint::evaluate([[0, 70], [18, 61]], 18, 62, .5)['status']);
        $this->assertNull(PumpDutyPoint::evaluate([[0, 70], [18, 63]], 19, 62, .5)['head']);
    }

    public function test_interpolates_only_between_paired_points_and_reports_actual_margin(): void
    {
        $this->assertSame(18.0, PumpDutyPoint::flow(300, 'lmin'));
        $this->assertEqualsWithDelta(10.19716, PumpDutyPoint::head(1, 'bar'), .00001);
        $a = PumpDutyPoint::evaluate([[10, 75], [20, 60]], 18, 62);
        $this->assertSame('passes', $a['status']);
        $this->assertSame(63.0, $a['head']);
        $this->assertSame(1.0, $a['margin']);
        $b = PumpDutyPoint::evaluate([[0, 100], [18, 76], [30, 40]], 18, 62);
        $this->assertSame(14.0, $b['margin']);
        $this->assertSame('insufficient', PumpDutyPoint::evaluate([[0, 100], [18, 55], [35, 0]], 18, 62)['status']);
        $this->assertSame('outside', PumpDutyPoint::evaluate([[0, 100], [15, 70]], 18, 62)['status']);
        $this->assertSame('unknown', PumpDutyPoint::evaluate(null, 18, 62)['status']);
    }

    public function test_rejects_malformed_points_and_flags_boundaries_and_excess_without_extrapolation(): void
    {
        foreach ([[[0, 1], [0, 3]], [[5, 6], [1, 2]], [[0, -1], [2, 3]], [[-.5, 1], [2, 3]], [[0, 1], [INF, 2]], ['q' => [0, 1], 'h' => [2, 3]]] as $points) {
            $this->assertFalse(PumpDutyPoint::valid($points));
        }
        $this->assertTrue(PumpDutyPoint::evaluate([[0, 100], [18, 76]], 18, 62)['boundary']);
        $this->assertTrue(PumpDutyPoint::evaluate([[0, 200], [18, 150]], 18, 62)['excess']);
        $this->assertSame('outside', PumpDutyPoint::evaluate([[10, 75], [20, 60]], 9.99, 62)['status']);
    }
}

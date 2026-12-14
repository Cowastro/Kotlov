<?php

namespace Tests\Unit;

use App\Services\PumpDutyPoint;
use PHPUnit\Framework\TestCase;

class PumpCatalogGraphManifestTest extends TestCase
{
    public function test_the_entire_audited_catalogue_is_covered_without_inventing_frequency_or_extrapolating(): void
    {
        $path = dirname(__DIR__, 2).'/database/data/pump-catalog-graphs-2026-12-14.jsonl';
        $handle = fopen($path, 'rb');
        $ids = $hashes = $examples = [];
        $lines = 0;
        while (($text = fgets($handle)) !== false) {
            $row = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('ready', $row['status']);
            $this->assertNull($row['frequency_hz'], 'Uploaded images do not state a verified electrical frequency.');
            $this->assertArrayNotHasKey($row['product_id'], $ids);
            $ids[$row['product_id']] = true;
            $hashes[$row['source_sha256']] = true;
            foreach ($row['lines'] as $line) {
                $this->assertLessThanOrEqual(41, count($line['points']));
                $this->assertTrue(PumpDutyPoint::valid($line['points']));
                $this->assertGreaterThan(0, $line['head_uncertainty_m']);
                $lines++;
            }
            if (in_array($row['sku'], ['KOTLOV-004011', 'KOTLOV-024598', 'KOTLOV-026712'], true)) {
                $examples[$row['sku']] = $row;
            }
        }
        fclose($handle);
        $this->assertCount(3779, $ids);
        $this->assertCount(2369, $hashes);
        $this->assertSame(4071, $lines);
        $small = $examples['KOTLOV-004011']['lines'][0];
        $this->assertSame('outside', PumpDutyPoint::evaluate($small['points'], 18, 62)['status']);
        $this->assertEqualsWithDelta(17.179, PumpDutyPoint::evaluate($small['points'], 8, 10)['head'], .02);
        $this->assertEqualsWithDelta(63.727, PumpDutyPoint::evaluate($examples['KOTLOV-024598']['lines'][0]['points'], 18, 62)['head'], .02);
        $this->assertEqualsWithDelta(62.551, PumpDutyPoint::evaluate($examples['KOTLOV-026712']['lines'][0]['points'], 18, 62)['head'], .02);
    }
}

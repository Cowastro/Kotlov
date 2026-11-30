<?php

namespace Tests\Unit;

use App\Console\Commands\SyncLigmetCommand;
use PHPUnit\Framework\TestCase;

class LigmetCardNameTest extends TestCase
{
    public function test_brand_is_prepended_only_when_the_name_lacks_it(): void
    {
        $this->assertSame('Stoker 150-G', SyncLigmetCommand::cardName('Stoker', 'Stoker 150-G'));
        $this->assertSame('Отопительная печь ComfortProm Baron 100', SyncLigmetCommand::cardName('ComfortProm', 'Отопительная печь ComfortProm Baron 100'));
        $this->assertSame('Варвара Отопительный камин Гармония 105', SyncLigmetCommand::cardName('Варвара', 'Отопительный камин Гармония 105'));
        $this->assertSame('Берёзка BULIK 150', SyncLigmetCommand::cardName('Берёзка', 'BULIK 150'));
    }
}

<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class AssistantPilotConcurrencyTest extends TestCase
{
    public function test_two_real_workers_share_one_five_message_budget(): void
    {
        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $path = $directory.'/assistant-five-'.bin2hex(random_bytes(8)).'.sqlite';
        touch($path);
        $worker = base_path('tests/Fixtures/assistant-five-worker.php');
        $processes = [];
        try {
            $seed = new Process([PHP_BINARY, $worker, $path, 'seed'], base_path());
            $seed->setTimeout(120);
            $seed->mustRun();
            $start = sprintf('%.4f', microtime(true) + 2);
            foreach ([1, 2] as $i) {
                $p = new Process([PHP_BINARY, $worker, $path, 'work', $start], base_path());
                $p->setTimeout(90);
                $p->start();
                $processes[] = $p;
            }
            $total = 0;
            foreach ($processes as $p) {
                $p->wait();
                $this->assertTrue($p->isSuccessful(), $p->getErrorOutput().$p->getOutput());
                $this->assertJson($p->getOutput(), $p->getOutput());
                $total += json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR)['processed'];
            }
            $status = new Process([PHP_BINARY, $worker, $path, 'status'], base_path());
            $status->mustRun();
            $this->assertJson($status->getOutput(), $status->getOutput());
            $r = json_decode($status->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(5, $total);
            $this->assertSame(5, $r['used']);
            $this->assertSame([1, 2, 3, 4, 5], $r['slots']);
            $this->assertSame(5, $r['unique_messages']);
            $this->assertSame(5, $r['assessments']);
            $this->assertSame(0, $r['cases']);
            $this->assertFalse($r['running']);
        } finally {
            foreach ($processes as $p) {
                if ($p->isRunning()) {
                    $p->stop();
                }
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

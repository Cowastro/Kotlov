<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real processes on one SQLite file: the boundary move and the pilot run race for the same pilot row.
 * Either the move wins (nothing behind the new boundary is taken) or the run wins (the move is refused);
 * never both, and the five-slot budget is never exceeded.
 */
class AssistantPilotBoundaryRaceTest extends TestCase
{
    /** @param list<string> $modes */
    private function race(array $modes): array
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
            (new Process([PHP_BINARY, $worker, $path, 'seed'], base_path()))->setTimeout(120)->mustRun();
            $start = sprintf('%.4f', microtime(true) + 2);
            foreach ($modes as $mode) {
                $p = new Process([PHP_BINARY, $worker, $path, $mode, $start], base_path());
                $p->setTimeout(90);
                $p->start();
                $processes[$mode.count($processes)] = $p;
            }
            $outputs = [];
            foreach ($processes as $key => $p) {
                $p->wait();
                $this->assertTrue($p->isSuccessful(), $p->getErrorOutput().$p->getOutput());
                $this->assertJson($p->getOutput(), $p->getOutput());
                $outputs[$key] = json_decode($p->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            }
            $status = (new Process([PHP_BINARY, $worker, $path, 'status'], base_path()))->mustRun();

            return [$outputs, json_decode($status->getOutput(), true, 512, JSON_THROW_ON_ERROR)];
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

    public function test_boundary_move_and_pilot_run_never_both_succeed(): void
    {
        [$out, $r] = $this->race(['move', 'work']);
        $moved = $out['move0']['moved'];
        $processed = $out['work1']['processed'];

        $this->assertLessThanOrEqual(5, $r['used']);
        $this->assertSame($r['used'], count($r['slots']));
        $this->assertSame($r['used'], $r['unique_messages']);
        $this->assertSame($processed, $r['used']);
        if ($moved) {
            // The move won: the boundary is the newest message and the backlog behind it was not taken.
            $this->assertSame($r['max_message_id'], $r['after_message_id']);
            $this->assertSame(0, $r['used']);
        } else {
            // The run won: it took five backlog messages, the move was refused and the boundary stayed.
            $this->assertTrue($out['move0']['refused'] ?? false);
            $this->assertSame(5, $r['used']);
            $this->assertLessThan($r['min_entry_message_id'], $r['after_message_id']);
        }
        $this->assertFalse($r['running']);
    }

    public function test_two_concurrent_moves_leave_one_consistent_boundary_and_no_slots(): void
    {
        [$out, $r] = $this->race(['move', 'move']);

        $this->assertSame(1, (int) $out['move0']['moved'] + (int) $out['move1']['moved'], 'exactly one move writes; the other finds nothing to move');
        $this->assertSame($r['max_message_id'], $r['after_message_id']);
        $this->assertSame(0, $r['used']);
        $this->assertSame([], $r['slots']);
    }
}

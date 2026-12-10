<?php

namespace Tests\Unit;

use Kotlov\Acceptance\OneTelegramSignal;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../tools/dot-demo/OneTelegramSignal.php';
final class OneTelegramSignalTest extends TestCase
{
    private function plan(): array
    {
        return ['test_id' => str_repeat('a', 32), 'chat_id' => -100123, 'issued_at' => 100, 'expires_at' => 1000, 'url' => OneTelegramSignal::TEST_URL];
    }

    private function api(bool $valid = true): object
    {
        return new class($valid)
        {
            public int $calls = 0;

            public function __construct(private bool $valid) {}

            public function getMe(): array
            {
                return ['ok' => true, 'result' => ['id' => 8923779519, 'username' => 'Kotlov_notbot']];
            }

            public function sendMessage($chat, $text, $extra): array
            {
                $this->calls++;

                return ['ok' => true, 'result' => ['from' => ['id' => $this->valid ? 8923779519 : 1, 'is_bot' => true], 'chat' => ['id' => (int) $chat], 'message_id' => 42, 'date' => 150, 'text' => $text]];
            }
        };
    }

    public function test_default_does_not_send_or_create_receipt(): void
    {
        $api = $this->api();
        $dir = sys_get_temp_dir().'/codex-dot-receipt-'.bin2hex(random_bytes(6));
        $result = OneTelegramSignal::run($this->plan(), $api, '-100123', $dir, now: 200);
        self::assertSame('dry_run_only', $result['status']);
        self::assertSame(0, $api->calls);
        self::assertDirectoryDoesNotExist($dir);
    }

    public function test_real_reply_identity_is_required_and_claim_prevents_resend(): void
    {
        foreach ([true, false] as $valid) {
            $api = $this->api($valid);
            $dir = sys_get_temp_dir().'/codex-dot-receipt-'.bin2hex(random_bytes(6));
            try {
                $result = OneTelegramSignal::run($this->plan(), $api, '-100123', $dir, 'send-once', 200);
                self::assertSame($valid ? 'accepted_verified' : 'delivery_unknown', $result['status']);
                try {
                    OneTelegramSignal::run($this->plan(), $api, '-100123', $dir, 'send-once', 200);
                    self::fail('Resend allowed');
                } catch (\RuntimeException $e) {
                    self::assertStringContainsString('already claimed', $e->getMessage());
                }
                self::assertSame(1, $api->calls);
            } finally {
                @unlink($dir.'/'.str_repeat('a', 32).'.json');
                @rmdir($dir);
            }
        }
    }

    public function test_expired_plan_is_rejected_before_send(): void
    {
        $api = $this->api();
        $this->expectException(\RuntimeException::class);
        OneTelegramSignal::run($this->plan(), $api, '-100123', 'unused', 'send-once', 1001);
    }

    public function test_wrong_group_is_rejected_before_send(): void
    {
        $api = $this->api();
        $this->expectException(\RuntimeException::class);
        OneTelegramSignal::run($this->plan(), $api, '-100999', 'unused', 'send-once', 200);
    }

    public function test_new_explicit_fixture_only_prepares_exact_loopback_target_without_sending(): void
    {
        $fixture = ['test_id' => str_repeat('a', 32), 'task_id' => 8, 'thread_id' => 8,
            'url' => 'http://127.0.0.1:8796/admin/crm-mail-threads/8?dot_task=8'];
        $plan = array_replace($this->plan(), ['url' => $fixture['url']]);
        $api = $this->api();
        $result = OneTelegramSignal::run($plan, $api, '-100123', 'unused', now: 200, fixture: $fixture);
        self::assertSame('dry_run_only', $result['status']);
        self::assertSame(0, $api->calls);
        self::assertSame($fixture['url'], $result['url']);
        self::assertStringContainsString('DOT-8 TEST-', $result['text']);
        $fixture['url'] = 'https://kotlov.by/admin/crm-mail-threads/8?dot_task=8';
        $this->expectException(\RuntimeException::class);
        OneTelegramSignal::run($plan, $api, '-100123', 'unused', now: 200, fixture: $fixture);
    }
}

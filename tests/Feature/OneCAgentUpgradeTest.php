<?php

namespace Tests\Feature;

use App\Models\OneCAgentTask;
use App\Models\OneCAgentToken;
use App\Services\Integrations\OneCBridge\AgentUpgrade;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class OneCAgentUpgradeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::store('file')->forget(AgentUpgrade::KEY);
        config(['onec.agent.watchdog.enabled' => false]);
    }

    protected function tearDown(): void
    {
        Cache::store('file')->forget(AgentUpgrade::KEY);
        parent::tearDown();
    }

    private function callUpgrade(string $key, string $nonce, string $action = 'drain')
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$key])->post('/1c/agent/upgrade', compact('nonce', 'action'));
    }

    public function test_drain_blocks_new_claims_without_cancelling_inflight_tasks_or_changing_business_data(): void
    {
        [$token, $key] = OneCAgentToken::issue('existing', null);
        $token->forceFill(['agent_version' => '20'])->save();
        $running = OneCAgentTask::create(['title' => 'active read', 'type' => 'odata_read', 'status' => 'sending', 'payload' => ['queries' => []]]);
        $queued = OneCAgentTask::create(['title' => 'waiting read', 'type' => 'odata_read', 'status' => 'queued', 'payload' => ['queries' => []]]);
        $nonce = (string) Str::uuid();
        $this->callUpgrade($key, $nonce)->assertOk()->assertSee('draining|'.$nonce.'|1|180');
        $this->assertNull(app(OneCAgentTasks::class)->claimNext(['odata_read'], 21));
        $this->assertSame('sending', $running->fresh()->status);
        $this->assertSame('queued', $queued->fresh()->status);
        $this->withHeaders(['Authorization' => 'Bearer '.$key, 'X-Kotlov-Agent' => '20'])->post('/1c/agent/tasks/'.$running->id.'/result', ['ok' => 1])->assertOk();
        $this->assertSame('done', $running->fresh()->status);
        $this->callUpgrade($key, $nonce, 'status')->assertOk()->assertSee('draining|'.$nonce.'|0|180');
        $this->assertSame('20', $token->fresh()->getAttribute('agent_version'));
        $this->callUpgrade($key, $nonce, 'resume')->assertOk();
        $this->assertSame($queued->id, app(OneCAgentTasks::class)->claimNext(['odata_read'], 21)->id);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('product_label_documents', 0);
    }

    public function test_no_authentication_or_invalid_nonce_cannot_drain(): void
    {
        $this->post('/1c/agent/upgrade', ['nonce' => Str::uuid(), 'action' => 'drain'])->assertUnauthorized();
        [, $key] = OneCAgentToken::issue('existing', null);
        $this->callUpgrade($key, 'bad')->assertSessionHasErrors('nonce');
        $this->assertFalse(AgentUpgrade::draining());
    }

    public function test_foreign_nonce_cannot_resume_or_renew_owned_drain(): void
    {
        [, $key] = OneCAgentToken::issue('existing', null);
        $nonce = (string) Str::uuid();
        $this->callUpgrade($key, $nonce)->assertOk();
        $this->callUpgrade($key, (string) Str::uuid(), 'resume')->assertConflict();
        $this->callUpgrade($key, (string) Str::uuid(), 'status')->assertConflict();
        $this->assertTrue(AgentUpgrade::draining());
    }

    public function test_multiple_agents_and_expired_drain_fail_closed(): void
    {
        [$token, $key] = OneCAgentToken::issue('existing', null);
        [$other] = OneCAgentToken::issue('other', null);
        $nonce = (string) Str::uuid();
        $this->callUpgrade($key, $nonce)->assertConflict();
        $other->update(['revoked_at' => now()]);
        $this->callUpgrade($key, $nonce)->assertOk();
        Cache::store('file')->forget(AgentUpgrade::KEY);
        $this->callUpgrade($key, $nonce, 'status')->assertConflict();
        $this->assertFalse(AgentUpgrade::draining());
    }
    public function test_published_upgrade_pin_matches_the_lf_agent_bytes_and_version(): void
    {
        // Git and the Linux server publish LF. Windows tooling must not pin its CRLF working copy.
        $agent = str_replace("\r\n", "\n", file_get_contents(public_path('downloads/onec-agent/agent.ps1')));
        $upgrade = file_get_contents(public_path('downloads/onec-agent/upgrade.ps1'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $agent);
        $this->assertSame(1, preg_match("/ExpectedSha256 = '([a-f0-9]{64})'/", $upgrade, $m));
        $this->assertSame(hash('sha256', $agent), $m[1]);
        $version = (string) config('onec.agent.version');
        $this->assertStringContainsString("ExpectedVersion = '".$version."'", $upgrade);
        $this->assertStringContainsString("\$AgentVersion = '".$version."'", $agent);
    }

}

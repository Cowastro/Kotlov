<?php

namespace Tests\Feature;

use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CrmMailClientsAwaitingReplyReportTest extends TestCase
{
    use RefreshDatabase;

    /** The same patterns .github/workflows/server-artisan.yml lets through to the Actions log. */
    private const SAFE_LINES = [
        '/^metric\.clients_awaiting\.[a-z0-9_]+=[0-9]+$/',
        '/^audit\.clients_awaiting\.thread=[0-9]+:(shown|hidden):[a-z0-9_]+:([0-9]{8}T[0-9]{4}|-):[0-9]+:([0-9]{8}T[0-9]{4}|-)$/',
    ];

    private CrmMailbox $mailbox;

    public function test_report_names_each_reason_reads_only_and_prints_no_personal_data(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 15:00:00', 'UTC')); // 18:00 Minsk; window from 08.12 00:00 Minsk
        $this->mailbox = CrmMailbox::query()->create(['name' => 'Report', 'email' => 'report@kotlov.by', 'username' => 'report@kotlov.by', 'is_enabled' => true]);
        $owner = User::factory()->create(['role' => 'manager', 'is_active' => true, 'name' => 'Ольга Секретная']);

        $waiting = $this->thread('Иван Клиентов', 'ivan.client@example.com', 'Котёл Секретный 24 кВт');
        $waiting->update(['assigned_user_id' => $owner->id, 'next_follow_up_at' => '2026-12-09 16:00:00']);
        $this->incoming($waiting, '2026-12-09 08:24:00');
        $this->outgoing($waiting, '2026-12-09 09:00:00', 'zakaz@supplier.example'); // supplier letter keeps it

        $blind = $this->thread('Пётр', 'petr@example.com', 'Насос');
        $this->incoming($blind, '2026-12-09 10:00:00');
        $this->outgoing($blind, '2026-12-09 11:00:00', null);

        $answered = $this->thread('Анна', 'anna@example.com', 'Бойлер');
        $this->incoming($answered, '2026-12-08 07:00:00');
        $this->outgoing($answered, '2026-12-08 08:00:00', 'anna@example.com');

        $spam = $this->thread('Спамер', 'spam@example.com', 'Выигрыш', 'spam');
        $this->incoming($spam, '2026-12-09 09:00:00');
        $closed = $this->thread('Закрыто', 'closed@example.com', 'Закрытая тема', 'closed');
        $this->incoming($closed, '2026-12-09 09:00:00');
        $won = $this->thread('Сделка', 'won@example.com', 'Сделка');
        $won->update(['sales_stage' => 'won']);
        $this->incoming($won, '2026-12-09 09:00:00');
        $supplier = $this->thread('Поставщик', 'sales@supplier.example', 'Прайс поставщика');
        $supplier->update(['supplier_id' => Supplier::query()->create(['name' => 'Поставщик', 'code' => 'report_supplier'])->id]);
        $this->incoming($supplier, '2026-12-09 09:00:00');
        $vek = $this->thread('21vek', 'orders@21vek.by', 'Заказ маркетплейса');
        $this->incoming($vek, '2026-12-09 09:00:00');
        $marketing = $this->thread('Агентство', 'seo@agency.example', 'Продвижение');
        $this->assess($this->incoming($marketing, '2026-12-09 09:00:00'), 'marketing');
        $offer = $this->thread('Стройфирма', 'build@firm.example', 'Предоставляем данный перечень услуг:');
        $this->incoming($offer, '2026-12-09 13:55:00');
        $old = $this->thread('Давний', 'old@example.com', 'Старый запрос');
        $this->incoming($old, '2026-12-07 20:59:00'); // 07.12 23:59 Minsk: outside the window

        $before = $this->snapshot();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace|create|drop|alter|truncate)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $this->assertSame(0, Artisan::call('crm-mail:clients-awaiting-reply-report'));
        $output = Artisan::output();

        $this->assertSame([], $writes);
        $this->assertSame($before, $this->snapshot());
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));
        foreach ($lines as $line) {
            $this->assertTrue(collect(self::SAFE_LINES)->contains(fn (string $pattern): bool => (bool) preg_match($pattern, $line)), 'Unsafe line: '.$line);
        }
        $this->assertStringNotContainsString('@', $output);
        foreach (['Иван', 'Клиентов', 'Секретн', 'Ольга', 'supplier.example', 'Котёл', 'Насос', 'услуг', 'Прайс', 'kotlov.by', 'example'] as $private) {
            $this->assertStringNotContainsString($private, $output);
        }

        $expected = [
            "audit.clients_awaiting.thread={$waiting->id}:shown:waiting:20261209T1124:{$owner->id}:20261209T1900",
            "audit.clients_awaiting.thread={$blind->id}:shown:unconfirmed_outgoing_without_recipients:20261209T1300:0:-",
            "audit.clients_awaiting.thread={$answered->id}:hidden:answered_to_client:20261208T1000:0:-",
            "audit.clients_awaiting.thread={$spam->id}:hidden:spam:20261209T1200:0:-",
            "audit.clients_awaiting.thread={$closed->id}:hidden:closed:20261209T1200:0:-",
            "audit.clients_awaiting.thread={$won->id}:hidden:won_lost:20261209T1200:0:-",
            "audit.clients_awaiting.thread={$supplier->id}:hidden:supplier:20261209T1200:0:-",
            "audit.clients_awaiting.thread={$vek->id}:hidden:21vek:-:0:-",
            "audit.clients_awaiting.thread={$marketing->id}:hidden:classifier_marketing:-:0:-",
            "audit.clients_awaiting.thread={$offer->id}:hidden:service_offer:-:0:-",
        ];
        $this->assertSame($expected, array_values(array_filter($lines, fn (string $line): bool => str_starts_with($line, 'audit.'))));
        foreach ([
            'metric.clients_awaiting.window_start=202612080000', 'metric.clients_awaiting.classifier_enabled=0',
            'metric.clients_awaiting.candidates=10', 'metric.clients_awaiting.shown=2', 'metric.clients_awaiting.hidden=8',
            'metric.clients_awaiting.unconfirmed=1', 'metric.clients_awaiting.reason_spam=1', 'metric.clients_awaiting.reason_21vek=1',
            'metric.clients_awaiting.reason_classifier_marketing=1', 'metric.clients_awaiting.reason_service_offer=1',
            'metric.clients_awaiting.reason_answered_to_client=1',
        ] as $metric) {
            $this->assertContains($metric, $lines);
        }
        $this->assertStringNotContainsString("thread={$old->id}:", $output);
    }

    private function snapshot(): string
    {
        return json_encode([
            CrmMailThread::withTrashed()->orderBy('id')->get()->map->getAttributes(),
            CrmMailMessage::query()->orderBy('id')->get()->map->getAttributes(),
            DB::table('crm_mail_message_reads')->count(),
            DB::table('crm_mail_assessments')->count(),
        ]);
    }

    private function thread(string $name, string $email, string $subject, string $status = 'new'): CrmMailThread
    {
        return $this->mailbox->threads()->create([
            'thread_key' => fake()->uuid(), 'participant_name' => $name, 'participant_email' => $email,
            'subject' => $subject, 'status' => $status, 'last_message_at' => now(),
        ]);
    }

    private function incoming(CrmMailThread $thread, string $at): CrmMailMessage
    {
        return $thread->messages()->create([
            'mailbox_id' => $this->mailbox->id, 'direction' => 'incoming', 'from_name' => $thread->participant_name,
            'from_email' => $thread->participant_email, 'subject' => $thread->subject, 'text_body' => 'Текст '.$thread->subject,
            'received_at' => $at, 'is_read' => true,
        ]);
    }

    private function outgoing(CrmMailThread $thread, string $at, ?string $to): void
    {
        $thread->messages()->create([
            'mailbox_id' => $this->mailbox->id, 'direction' => 'outgoing', 'from_email' => $this->mailbox->email,
            'to' => $to ? [['name' => null, 'email' => $to]] : null, 'subject' => 'Re: '.$thread->subject,
            'received_at' => $at, 'sent_at' => $at, 'is_read' => true,
        ]);
    }

    private function assess(CrmMailMessage $message, string $category): void
    {
        CrmMailAssessment::query()->create([
            'message_id' => $message->id, 'thread_id' => $message->thread_id, 'input_hash' => str_repeat('b', 64),
            'category' => $category, 'workstream' => 'mail', 'action_required' => false, 'reply_required' => false, 'payload' => [],
        ]);
    }
}

<?php

use App\Models\CommercialContract;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\User;
use App\Services\DotReview\DotReview;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Only synthetic records in the existing isolated SQLite demo. Never sends a signal.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'dot-control-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8796' || config('services.telegram.bot_token')) {
    throw new RuntimeException('Dedicated isolated testing SQLite and loopback without credentials required.');
}
$actor = User::where('email', 'dot-control-demo@example.test')->sole();
$box = CrmMailbox::where('email', 'synthetic-inbox@example.test')->sole();
$make = function (string $key, string $subject, string $body) use ($actor, $box) {
    $thread = CrmMailThread::firstOrCreate(['thread_key' => 'isolated-e2e-'.$key], ['mailbox_id' => $box->id,
        'participant_email' => 'synthetic-client@example.test', 'subject' => 'СИНТЕТИЧЕСКАЯ КОПИЯ: '.$subject,
        'status' => 'in_progress', 'sales_stage' => 'negotiation', 'assigned_user_id' => $actor->id, 'manager_note' => 'Только изолированная UI-приёмка.']);
    $message = $thread->messages()->firstOrCreate(['message_id' => 'isolated-e2e-'.$key.'@example.test'], ['mailbox_id' => $box->id,
        'direction' => 'incoming', 'from_email' => 'synthetic-client@example.test', 'received_at' => now()->subMinutes(5), 'text_body' => $body]);

    return [$thread, $message];
};
[$second, $incoming] = $make('telegram-second', 'один новый Telegram-тест', 'Нужны 2 насоса PUMP-90. Рабочая точка и питание не указаны. Подготовьте конкретный вопрос; наличие и цена неизвестны.');
$task = app(DotReview::class)->request($second, $actor);
$manifestPath = storage_path('app/dot-second-fixture.json');
if (! file_exists($manifestPath)) {
    file_put_contents($manifestPath, json_encode(['test_id' => bin2hex(random_bytes(16)), 'task_id' => $task->id, 'thread_id' => $second->id, 'url' => $task->cardUrl()], JSON_THROW_ON_ERROR));
}
$manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
if ($manifest['task_id'] !== $task->id || $manifest['thread_id'] !== $second->id) {
    throw new RuntimeException('Fixture identity mismatch');
}
echo json_encode($manifest + ['state' => $task->state, 'result_empty' => $task->result === null, 'message_id' => $incoming->id,
    'real_telegram_sent' => false, 'paused' => DB::table('office_assistant_controls')->where('id', 1)->value('paused')], JSON_UNESCAPED_SLASHES)."\n";
if (! in_array('--cases', $argv, true)) {
    exit;
}
[$flanges, $f] = $make('1426', 'сценарий 1426 — фланцы, не старый клапан', 'Прошу КП на два фланца DN50 PN10, сталь 20, по 1 шт., крепёж. Старый клапан к этому запросу не относится.');
[$accepted, $a] = $make('1571', 'сценарий 1571 — согласованные две позиции', 'Подтверждаем AFRISO 63802 × 1 и Electrolux ETB-16 × 1, всего 186,43 BYN. Просим договор.');
[$relays, $r] = $make('1580', 'сценарий 1580 — реле PT/5', 'Прошу КП на реле PT/5 500 В, 3 позиции. Нужен паспорт с подтверждением 500 В.');
[$mixed, $m] = $make('1584', 'сценарий 1584 — смешанная ветка поставщика', 'Информация по реле в ссылках. Условие 500 В явно не подтверждено.');
$sent = function ($thread, $key, $text) use ($box) {
    return $thread->messages()->firstOrCreate(['message_id' => 'isolated-sent-'.$key.'@example.test'],
        ['mailbox_id' => $box->id, 'direction' => 'outgoing', 'from_email' => $box->email, 'to' => [['email' => 'synthetic-supplier@example.test']],
            'sent_at' => now(), 'received_at' => now(), 'text_body' => $text]);
};
$flangeRequests = [];
foreach ([1, 2] as $n) {
    $flangeRequests[] = $sent($mixed, 'flange-'.$n, 'Просим цену и срок: фланцы DN50 PN10, сталь 20, по 1 шт., крепёж.')->id;
}
$relayRequest = $sent($mixed, 'relay', 'Просим цену на реле PT/5, подтверждение 500 В и паспорт.');
$pumpRequest = $sent($mixed, 'pump', 'Другой запрос: насос UNIPUMP PUMP-90, 1 шт. Не относится к реле.');
$doc = CommercialDocument::firstOrCreate(['number' => 'TEST-INVOICE-1571'], ['type' => 'invoice', 'status' => 'draft',
    'crm_mail_thread_id' => $accepted->id, 'created_by' => $actor->id, 'manager_id' => $actor->id, 'currency' => 'BYN', 'client_name' => 'Синтетический покупатель',
    'client_email' => 'synthetic-client@example.test', 'seller_snapshot' => ['name' => 'Synthetic seller'], 'total' => 186.43]);
foreach (['AFRISO 63802' => 46.43, 'Electrolux ETB-16' => 140] as $name => $price) {
    $doc->items()->firstOrCreate(['name' => $name], ['quantity' => 1, 'unit' => 'шт.', 'unit_price' => $price, 'line_total' => $price]);
}
$contract = CommercialContract::firstOrCreate(['commercial_document_id' => $doc->id, 'number' => 'TEST-CONTRACT-1571'],
    ['created_by' => $actor->id, 'status' => 'generated', 'seller_snapshot' => ['name' => 'Synthetic seller'], 'buyer_snapshot' => ['name' => 'Synthetic buyer'], 'terms_snapshot' => []]);
$ids = [];
foreach ([$flanges, $accepted, $relays] as $thread) {
    $ids[$thread->thread_key] = ['thread_id' => $thread->id, 'task_id' => app(DotReview::class)->request($thread, $actor)->id];
}
echo json_encode(['cases' => $ids, 'mixed_thread_id' => $mixed->id, 'flange_requests' => $flangeRequests, 'relay_request' => $relayRequest->id, 'pump_request' => $pumpRequest->id,
    'invoice_id' => $doc->id, 'contract_id' => $contract->id], JSON_UNESCAPED_SLASHES)."\n";

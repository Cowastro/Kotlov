<?php
// Only an isolated synthetic SQLite demo; no real inbox or outbound transport.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'dot-control-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8796' || config('services.telegram.bot_token')) {
    fwrite(STDERR, "Refused: a dedicated testing SQLite database and loopback origin without Telegram credentials are required.\n");
    exit(2);
}
$actor = App\Models\User::firstOrCreate(['email' => 'dot-control-demo@example.test'], ['name' => 'Demo operator', 'role' => 'admin', 'is_active' => true, 'is_crm_user' => true, 'password' => Illuminate\Support\Facades\Hash::make('password')]);
$box = App\Models\CrmMailbox::firstOrCreate(['email' => 'synthetic-inbox@example.test'], ['name' => 'Synthetic demo only', 'username' => 'fixture', 'is_enabled' => true]);
App\Models\DotReviewConnection::firstOrCreate(['id' => 1], ['enabled' => true, 'mailbox_ids' => [$box->id], 'event_types' => ['customer_message'], 'enabled_at' => now()->subMinute(), 'telegram_chat_id' => '-100123', 'telegram_bot_id' => '123', 'updated_by' => $actor->id]);
$thread = App\Models\CrmMailThread::firstOrCreate(['thread_key' => 'isolated-dot-control-demo'], ['mailbox_id' => $box->id, 'participant_email' => 'synthetic-client@example.test', 'subject' => 'ИЗОЛИРОВАННЫЙ ТЕСТ: запрос насоса', 'status' => 'in_progress', 'assigned_user_id' => $actor->id, 'manager_note' => 'Синтетическая карточка. Реального клиента и отправок нет.']);
$message = $thread->messages()->firstOrCreate(['message_id' => 'isolated-dot-demo@example.test'], ['mailbox_id' => $box->id, 'direction' => 'incoming', 'from_email' => 'synthetic-client@example.test', 'received_at' => now(), 'text_body' => 'Нужны два насоса PUMP-90. Точная рабочая точка и питание не указаны. Наличие и цена не подтверждены.']);
app(App\Services\CrmMail\IncomingMailTelegramNotifier::class)->send($message);
$task = App\Models\DotReviewTask::where('message_id', $message->id)->sole();
echo json_encode(['synthetic_only' => true, 'real_telegram_sent' => false, 'thread_url' => $task->cardUrl(), 'task_code' => $task->code(), 'state' => $task->state, 'signal_example_only' => app(App\Services\DotReview\DotSignals::class)->text($task)], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);

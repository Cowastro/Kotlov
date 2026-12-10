<?php

use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\User;
use App\Services\CrmMail\IncomingMailTelegramNotifier;
use App\Services\DotReview\DotReview;
use App\Services\DotReview\DotSignals;
use App\Services\TelegramApi;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

// Isolated negative fixture: one fake rejected transport attempt, never an actual post.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'dot-control-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8796' || config('services.telegram.bot_token')) {
    throw new RuntimeException('Dedicated isolated testing SQLite and loopback without credentials required.');
}
$actor = User::firstOrCreate(['email' => 'dot-overdue-manager@example.test'], ['name' => 'Synthetic overdue manager', 'role' => 'manager', 'is_active' => true, 'is_crm_user' => true, 'password' => Hash::make('password')]);
$box = CrmMailbox::where('email', 'synthetic-inbox@example.test')->sole();
$connection = DotReviewConnection::findOrFail(1);
$oldDiagnostic = $connection->only(['last_error', 'last_signal_at']);
$api = new class extends TelegramApi
{
    public int $calls = 0;

    public function sendMessage(string|int $chatId, string $text, array $extra = []): array
    {
        $this->calls++;

        return ['ok' => false, 'error_code' => 503];
    }
};
$app->instance(TelegramApi::class, $api);
config(['services.telegram.bot_token' => '123:fixture', 'services.telegram.mail_chat_id' => '-100123']);
try {
    $existing = CrmMailThread::where('thread_key', 'isolated-overdue-undelivered')->first();
    if (! $existing) {
        Carbon::setTestNow(now()->subMinutes(20));
    }
    $thread = CrmMailThread::firstOrCreate(['thread_key' => 'isolated-overdue-undelivered'], ['mailbox_id' => $box->id, 'participant_email' => 'overdue-fixture@example.test',
        'subject' => 'СИНТЕТИЧЕСКИЙ ТЕСТ: недоставленный сигнал', 'status' => 'in_progress', 'sales_stage' => 'negotiation', 'assigned_user_id' => $actor->id, 'manager_note' => 'Overdue fixture note stays']);
    $message = $thread->messages()->firstOrCreate(['message_id' => 'isolated-overdue-undelivered@example.test'], ['mailbox_id' => $box->id, 'direction' => 'incoming', 'from_email' => 'overdue-fixture@example.test', 'received_at' => now(), 'text_body' => 'Просим КП на насос DEMO-OVERDUE, 2 шт. Наличие не подтверждено.']);
    $task = app(DotReview::class)->request($thread, $actor);
    if (! $existing) {
        if (app(DotSignals::class)->send($task->id) || $api->calls !== 1) {
            throw new RuntimeException('Expected one fake rejected attempt');
        }
    }
    $notice = $actor->notifications()->sole();
    Carbon::setTestNow();
    $due = Carbon::parse($notice->data['dot_mail_control']['due_at']);
    if (! $due->isPast()) {
        throw new RuntimeException('Expected overdue control');
    }
    app(IncomingMailTelegramNotifier::class)->send($message);
    app(IncomingMailTelegramNotifier::class)->send($message);
    $after = $actor->notifications()->sole();
    if ($notice->id !== $after->id || $notice->data !== $after->data || $after->read_at !== null) {
        throw new RuntimeException('Overdue control changed or duplicated');
    }
    $task = $task->fresh();
    if ($task->result !== null || $task->state !== 'waiting' || $task->signal_state !== 'failed' || $task->signal_attempts !== 1) {
        throw new RuntimeException('Unexpected task state');
    }
    echo json_encode(['synthetic_only' => true, 'task_id' => $task->id, 'thread_id' => $thread->id, 'message_id' => $message->id, 'owner_id' => $actor->id,
        'signal_state' => $task->signal_state, 'attempts' => $task->signal_attempts, 'result_empty' => $task->result === null, 'state' => $task->state, 'opened_at' => $task->opened_at,
        'notification_id' => $after->id, 'notifications' => $actor->notifications()->count(), 'body' => $after->data['body'], 'url' => $after->data['actions'][0]['url'], 'due_at' => $due->toIso8601String(),
        'overdue' => true, 'real_telegram_sent' => false, 'stage' => $thread->fresh()->sales_stage], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
} finally {
    Carbon::setTestNow();
    $connection->update($oldDiagnostic);
}

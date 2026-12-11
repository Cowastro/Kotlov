<?php

use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\DotReviewTask;
use App\Models\User;
use App\Services\DotReview\DotReview;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Prepare ONE new synthetic task only. Never sends a signal or fills a result.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'dot-control-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8796' || config('services.telegram.bot_token')) {
    throw new RuntimeException('Dedicated isolated testing SQLite and loopback without credentials required.');
}
$path = storage_path('app/dot-next-e2e-fixture.json');
if (file_exists($path)) {
    $manifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $task = DotReviewTask::findOrFail($manifest['task_id']);
    if ($task->id === 2 || $task->thread_id !== $manifest['thread_id'] || $task->message_id !== $manifest['message_id']) {
        throw new RuntimeException('Fixture identity mismatch');
    }
} else {
    $actor = User::where('email', 'dot-control-demo@example.test')->sole();
    $box = CrmMailbox::where('email', 'synthetic-inbox@example.test')->sole();
    $nonce = bin2hex(random_bytes(16));
    $task = DB::transaction(function () use ($nonce, $actor, $box) {
        $thread = CrmMailThread::create(['mailbox_id' => $box->id, 'thread_key' => 'isolated-next-e2e-'.$nonce,
            'participant_email' => 'next-synthetic-client@example.test', 'subject' => 'СИНТЕТИЧЕСКИЙ E2E: новый запрос насоса',
            'status' => 'in_progress', 'sales_stage' => 'negotiation', 'assigned_user_id' => $actor->id, 'manager_note' => 'New isolated task; no external actions.']);
        $thread->messages()->create(['mailbox_id' => $box->id, 'message_id' => 'isolated-next-'.$nonce.'@example.test',
            'direction' => 'incoming', 'from_email' => 'next-synthetic-client@example.test', 'received_at' => now(),
            'text_body' => 'Прошу подобрать 2 насоса PUMP-DEMO-120. Нужно питание 230 В. Рабочие подача и напор не указаны. Подготовьте конкретное уточнение, не обещайте наличие и цену.']);

        return app(DotReview::class)->request($thread, $actor);
    });
    if ($task->id === 2 || $task->result !== null) {
        throw new RuntimeException('A new empty task is required');
    }
    $manifest = ['test_id' => $nonce, 'task_id' => $task->id, 'thread_id' => $task->thread_id, 'message_id' => $task->message_id,
        'url' => $task->cardUrl(), 'created_at' => now()->toIso8601String()];
    $file = fopen($path, 'x');
    if ($file === false) {
        throw new RuntimeException('Manifest already exists; stop instead of creating another fixture');
    }
    fwrite($file, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    fclose($file);
}
$task = $task->fresh();
echo json_encode($manifest + ['state' => $task->state, 'result_empty' => $task->result === null, 'post_sent' => false,
    'paused' => DB::table('office_assistant_controls')->where('id', 1)->value('paused')], JSON_UNESCAPED_SLASHES)."\n";

<?php

use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\DotReviewConnection;
use App\Models\DotReviewTask;
use App\Models\User;
use App\Services\CrmMail\IncomingMailTelegramNotifier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;

// Synthetic browser acceptance only; never calls an external transport.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'dot-control-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8796' || config('services.telegram.bot_token')) {
    throw new RuntimeException('Dedicated isolated testing SQLite and loopback without credentials required.');
}
$actor = User::firstOrCreate(['email' => 'dot-bell-manager@example.test'], ['name' => 'Synthetic assigned manager',
    'role' => 'manager', 'is_active' => true, 'is_crm_user' => true, 'password' => Hash::make('password')]);
$box = CrmMailbox::where('email', 'synthetic-inbox@example.test')->sole();
$settings = DotReviewConnection::findOrFail(1);
$enabled = $settings->enabled;
$settings->update(['enabled' => false]);
try {
    $thread = CrmMailThread::firstOrCreate(['thread_key' => 'isolated-bell-fallback'], ['mailbox_id' => $box->id,
        'participant_email' => 'hidden-client@example.test', 'subject' => 'PRIVATE-SUBJECT-MUST-NOT-LEAK', 'status' => 'in_progress', 'sales_stage' => 'negotiation',
        'assigned_user_id' => $actor->id, 'manager_note' => 'Existing synthetic manager note']);
    $message = $thread->messages()->firstOrCreate(['message_id' => 'isolated-bell-fallback@example.test'], ['mailbox_id' => $box->id,
        'direction' => 'incoming', 'from_email' => 'hidden-client@example.test', 'subject' => 'PRIVATE-SUBJECT-MUST-NOT-LEAK',
        'received_at' => now(), 'text_body' => 'Просим КП на насос PUMP-90, 2 шт. PRIVATE-BODY-MUST-NOT-LEAK +375290000000']);
    $notifier = app(IncomingMailTelegramNotifier::class);
    $notifier->send($message);
    $before = $actor->notifications()->get()->sole();
    $notifier->send($message);
    $after = $actor->notifications()->get()->sole();
    if ($before->id !== $after->id || $before->data !== $after->data) {
        throw new RuntimeException('Duplicate or deadline changed');
    }
    if (in_array('--accepted', $argv, true)) {
        // A simulated acceptance state ONLY: no API, no actual Telegram signal or fake buffer entry.
        $task = DotReviewTask::firstOrCreate(['message_id' => $message->id], ['thread_id' => $thread->id, 'source_thread_id' => $thread->id,
            'event_type' => 'manual_review', 'state' => 'waiting', 'signal_state' => 'accepted', 'signal_attempts' => 1]);
        if ($task->result !== null) {
            throw new RuntimeException('Unexpected result in bell fixture');
        }
        $notifier->send($message);
        $after = $actor->notifications()->get()->sole();
        if ($before->id !== $after->id || $before->data !== $after->data || $before->read_at != $after->read_at) {
            throw new RuntimeException('Acceptance hid or changed fallback');
        }
    }
    $serialized = json_encode($after->data);
    foreach (['PRIVATE-BODY', 'PRIVATE-SUBJECT', 'hidden-client@example.test', '+375290000000', 'PUMP-90'] as $private) {
        if (str_contains($serialized, $private)) {
            throw new RuntimeException('Private content leaked');
        }
    }
    echo json_encode(['synthetic_only' => true, 'message_id' => $message->id, 'thread_id' => $thread->id, 'owner_id' => $actor->id,
        'notifications' => $actor->notifications()->count(), 'notification_id' => $after->id, 'title' => $after->data['title'], 'body' => $after->data['body'],
        'url' => $after->data['actions'][0]['url'], 'due_at' => $after->data['dot_mail_control']['due_at'], 'read_at' => $after->read_at,
        'accepted_simulated' => in_array('--accepted', $argv, true), 'real_telegram_sent' => false], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
} finally {
    $settings->update(['enabled' => $enabled]);
}

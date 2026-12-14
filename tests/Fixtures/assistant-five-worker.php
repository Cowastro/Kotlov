<?php

use App\Models\CrmMailAssessment;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\User;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\FiveMessagePilot;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

// Isolated test process. It cannot connect to the configured application database.
$root = dirname(__DIR__, 2);
$path = $argv[1] ?? '';
if (realpath(dirname($path)) !== realpath($root.'/storage/framework/testing') || ! preg_match('/^assistant-five-[a-f0-9]+\.sqlite$/D', basename($path))) {
    exit(9);
}
foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:cHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHA=', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $path, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync'] as $k => $v) {
    putenv($k.'='.$v);
    $_ENV[$k] = $_SERVER[$k] = $v;
}
chdir($root);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Http::preventStrayRequests();
Queue::fake();
Mail::fake();
Notification::fake();
DB::statement('PRAGMA busy_timeout=10000');
if (($argv[2] ?? '') === 'seed') {
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('crm:assistant-install');
    $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
    $box = CrmMailbox::create(['name' => 'Parallel pilot', 'email' => 'parallel-five@example.test', 'username' => 'fixture', 'is_enabled' => true]);
    DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => true]);
} else {
    $actor = User::where('role', 'manager')->latest('id')->firstOrFail();
    $box = CrmMailbox::where('email', 'parallel-five@example.test')->sole();
}
config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subDay()->toIso8601String(), 'office_assistant.mailbox_ids' => [$box->id], 'mail_intent.enabled' => false]);
if (($argv[2] ?? '') === 'seed') {
    app(FiveMessagePilot::class)->prepare($actor);
    for ($i = 0; $i < 9; $i++) {
        $t = CrmMailThread::create(['mailbox_id' => $box->id, 'thread_key' => 'parallel:'.$i, 'participant_email' => 'fixture@example.test', 'status' => 'new']);
        CrmMailMessage::create(['thread_id' => $t->id, 'mailbox_id' => $box->id, 'direction' => 'incoming', 'from_email' => 'fixture@example.test', 'text_body' => 'Предлагаем котлы по акции', 'received_at' => now()]);
    }
} elseif (($argv[2] ?? '') === 'work') {
    while (microtime(true) < (float) ($argv[3] ?? 0)) {
        usleep(10000);
    }
    echo json_encode(['processed' => app(FiveMessagePilot::class)->process($actor)]);
} elseif (($argv[2] ?? '') === 'move') {
    while (microtime(true) < (float) ($argv[3] ?? 0)) {
        usleep(10000);
    }
    try {
        echo json_encode(['moved' => app(FiveMessagePilot::class)->moveBoundary($actor, true)['applied']]);
    } catch (RuntimeException $e) {
        echo json_encode(['moved' => false, 'refused' => true]);
    }
} else {
    echo json_encode(['used' => (int) DB::table('office_assistant_pilots')->value('used_count'), 'slots' => DB::table('office_assistant_pilot_entries')->orderBy('slot')->pluck('slot')->map(fn ($x) => (int) $x)->all(), 'unique_messages' => DB::table('office_assistant_pilot_entries')->distinct()->count('message_id'), 'assessments' => CrmMailAssessment::count(), 'cases' => OfficeAssistantCase::count(), 'running' => app(AssistantOwnership::class)->running(), 'after_message_id' => (int) DB::table('office_assistant_pilots')->value('after_message_id'), 'max_message_id' => (int) CrmMailMessage::max('id'), 'min_entry_message_id' => (int) DB::table('office_assistant_pilot_entries')->min('message_id')]);
}

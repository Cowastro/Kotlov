<?php

use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CommercialDocumentAccountSave;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPortal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;

// Only synthetic browser demo in its dedicated SQLite database.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || ! str_ends_with((string) config('database.connections.sqlite.database'), 'online-offer-demo.sqlite')
    || config('app.url') !== 'http://127.0.0.1:8797' || config('services.telegram.bot_token')) {
    throw new RuntimeException('Dedicated isolated testing demo required');
}
config(['services.sms_by.enabled' => false]);
$manager = User::firstOrCreate(['email' => 'demo-manager@example.test'], ['name' => 'Demo manager', 'role' => 'manager', 'is_active' => true, 'password' => Hash::make('password123')]);
$box = CrmMailbox::firstOrCreate(['email' => 'synthetic-sales@example.test'], ['name' => 'Synthetic shared', 'username' => 'fixture', 'is_enabled' => true]);
$thread = CrmMailThread::firstOrCreate(['thread_key' => 'synthetic-offer-save-1555'], ['mailbox_id' => $box->id, 'participant_email' => 'demo-client@example.test', 'subject' => 'Synthetic 1555 request', 'status' => 'in_progress', 'assigned_user_id' => $manager->id]);
$category = Category::firstOrCreate(['slug' => 'offer-demo-products'], ['name' => 'Демо-каталог', 'is_active' => true]);
$doc = CommercialDocument::firstOrCreate(['number' => 'ДЕМО-1555'], ['type' => 'quote', 'status' => 'sent', 'manager_id' => $manager->id, 'created_by' => $manager->id, 'crm_mail_thread_id' => $thread->id, 'client_name' => 'Покупатель демо', 'client_email' => 'demo-client@example.test', 'client_phone' => '+375290000000', 'currency' => 'BYN', 'payment_terms' => '100% предоплата', 'delivery_terms' => 'Самовывоз со склада', 'valid_until' => today()->addDays(5)]);
foreach ([['name' => 'Насос KOTLOV DEMO 25/6', 'slug' => 'demo-pump-25-6', 'sku' => 'DEMO-PUMP', 'price' => 180.50], ['name' => 'Кран шаровой DEMO DN25', 'slug' => 'demo-valve-dn25', 'sku' => 'DEMO-VALVE', 'price' => 25.00]] as $row) {
    $product = Product::firstOrCreate(['sku' => $row['sku']], $row + ['category_id' => $category->id, 'currency' => 'BYN', 'short_description' => 'Синтетический каталожный товар для проверки КП', 'is_active' => true, 'is_archived' => false]);
    $doc->items()->firstOrCreate(['sku' => $row['sku']], ['product_id' => $product->id, 'name' => $row['name'], 'unit' => 'шт.', 'quantity' => 1, 'unit_price' => $row['price']]);
}
$doc->recalculate();
$link = app(CommercialDocumentPortal::class)->publish($doc, $manager);
echo json_encode(['synthetic_only' => true, 'document_id' => $doc->id, 'number' => $doc->number, 'deal_id' => $thread->id, 'total' => $doc->fresh()->total, 'access_url' => app(CommercialDocumentPortal::class)->url($link), 'portal_public_id' => $link->public_id, 'client_email' => 'demo-client@example.test', 'account_exists' => User::where('email', 'demo-client@example.test')->exists(), 'saved_count' => CommercialDocumentAccountSave::count(), 'orders' => Order::count()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

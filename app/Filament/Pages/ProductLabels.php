<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\LabelItemUpdateTaskHandler;
use App\Services\ProductLabels\LabelOneCBarcodes;
use App\Services\ProductLabels\LabelPreview;
use BackedEnum;
use Filament\Pages\Page;

class ProductLabels extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-printer';

    protected static ?string $title = 'Этикетки из 1С';

    protected static ?string $slug = 'product-labels';

    protected string $view = 'filament.pages.product-labels';

    public static function getNavigationGroup(): ?string
    {
        return 'Продажи';
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->is_active && auth()->user()?->isManager() && OrderResource::canViewAny();
    }

    protected function getViewData(): array
    {
        app(LabelPreview::class)->authorize();
        $order = request('order') ? Order::findOrFail(request('order')) : null;
        app(LabelPreview::class)->authorize($order);
        $doc = request('document') ? ProductLabelDocument::findOrFail(request('document')) : ($order ? ProductLabelDocument::where('document_key', $order->onec_order_guid)->first() : null);
        $preview = null;
        $error = null;
        try {
            if ($doc) {
                $preview = app(LabelPreview::class)->inspect($doc, $order, request('format', '40x42'), (int) request('dpi', 300));
            }
        } catch (\DomainException $e) {
            $error = $e->getMessage();
        }
        $refs = OneCReference::where('kind', 'order')->where('deletion_mark', false)->when($order, fn ($q) => $q->where('ref_key', $order->onec_order_guid))
            ->when(request('number'), fn ($q) => $q->where('description', trim(request('number'))))->when(request('from'), fn ($q) => $q->where('code', '>=', request('from')))
            ->when(request('to'), fn ($q) => $q->where('code', '<=', request('to').'T23:59:59'))->when(request('organization'), fn ($q) => $q->where('data->org', request('organization')))->latest('synced_at')->limit(30)->get();
        $task = request('task') ? OneCAgentTask::where('created_by', auth()->id())->where(fn ($q) => $q->where('payload->product_labels', true)->orWhere('type', LabelItemUpdateTaskHandler::TYPE))->findOrFail(request('task')) : null;

        $barcodeResult = null;
        $barcodeError = session('label_barcode_error');
        if ($task && data_get($task->payload, 'label_barcode_check') && $task->status === OneCAgentTask::DONE) {
            try {
                $barcodeResult = app(LabelOneCBarcodes::class)->result($task);
            } catch (\DomainException $e) {
                $barcodeError = $e->getMessage();
            }
        }

        $canSee = function ($key): bool {
            foreach (Order::where('onec_order_guid', $key)->get() as $linked) {
                if (! OrderResource::canView($linked) || ! OrderResource::getEloquentQuery()->whereKey($linked->id)->exists()) {
                    return false;
                }
            }

            return true;
        };
        $refs = $refs->filter(fn ($ref) => $canSee($ref->ref_key));

        $batch = request('batch') ? ProductLabelBatch::where('user_id', auth()->id())->findOrFail(request('batch')) : null;

        return compact('batch', 'order', 'doc', 'preview', 'error', 'refs', 'task', 'barcodeResult', 'barcodeError') + ['documents' => ProductLabelDocument::when($order, fn ($q) => $q->where('document_key', $order->onec_order_guid))->latest('updated_at')->limit(30)->get()->filter(fn ($d) => $canSee($d->document_key)), 'organizations' => OneCReference::where('kind', 'organization')->where('deletion_mark', false)->get(),
            'batches' => $doc ? ProductLabelBatch::where('document_id', $doc->id)->where('user_id', auth()->id())->latest()->limit(10)->get() : collect()];
    }
}

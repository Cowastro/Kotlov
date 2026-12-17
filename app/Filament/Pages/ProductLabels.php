<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\LabelItemUpdateTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\ProductLabels\LabelOneCBarcodes;
use App\Services\ProductLabels\LabelOneCRead;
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
        $number = trim((string) request('number', $order?->onec_order_number ?: ''));
        $task = request('task') ? OneCAgentTask::where('created_by', auth()->id())->where(fn ($q) => $q->where('payload->product_labels', true)->orWhere('type', LabelItemUpdateTaskHandler::TYPE))->findOrFail(request('task')) : null;

        $number = old('number', $number ?: data_get($task?->payload, 'label_lookup_number', ''));
        $documentType = old('document_type', data_get($task?->payload, 'label_entity') === LabelOneCRead::ENTITIES['order'] || $order ? 'order' : 'shipment');
        $readOrders = [];
        $labelMetadata = null;
        if ($task && data_get($task->payload, 'parts.label_orders.code') === 200 && ! data_get($task->payload, 'label_document_key')) {
            $part = ODataReadTaskHandler::part($task, 'label_orders');
            foreach ($part['json']['value'] ?? [] as $row) {
                app(LabelPreview::class)->authorizeDocumentKey($row['Ref_Key']);
                app(LabelOneCRead::class)->authorizeRelatedOrders($row);
                if (! isset($task->payload['label_lookup_number']) || LabelOneCRead::lookupMatches($task->payload['label_lookup_number'], $row['Number'] ?? '')) {
                    $readOrders[] = $row;
                }
            }
            $labelMetadata = OneCAgentTask::when(data_get($task->payload, 'metadata_task_id'), fn ($q) => $q->whereKey($task->payload['metadata_task_id']))->where('created_by', auth()->id())->where('status', OneCAgentTask::DONE)->where('payload->product_labels', true)->where('payload->parts->label_metadata->code', 200)->latest('id')->first();
        }

        $labelTemplates = [];
        if ($task && $task->status === OneCAgentTask::DONE && data_get($task->payload, 'label_document_key')) {
            try {
                $labelTemplates = app(LabelOneCRead::class)->templates($task);
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            }
        }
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

        $batch = request('batch') ? ProductLabelBatch::where('user_id', auth()->id())->findOrFail(request('batch')) : null;

        return compact('batch', 'order', 'doc', 'preview', 'error', 'task', 'barcodeResult', 'barcodeError', 'number', 'readOrders', 'labelMetadata', 'documentType', 'labelTemplates') + ['documents' => ProductLabelDocument::when($order, fn ($q) => $q->where('document_key', $order->onec_order_guid))->latest('updated_at')->limit(30)->get()->filter(fn ($d) => $canSee($d->document_key)), 'organizations' => OneCReference::where('kind', 'organization')->where('deletion_mark', false)->get(),
            'batches' => $doc ? ProductLabelBatch::where('document_id', $doc->id)->where('user_id', auth()->id())->latest()->limit(10)->get() : collect()];
    }
}

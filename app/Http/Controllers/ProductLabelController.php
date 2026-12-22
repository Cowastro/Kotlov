<?php

namespace App\Http\Controllers;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\LabelCardRepairTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\ProductLabels\LabelCardRepair;
use App\Services\ProductLabels\LabelDocument;
use App\Services\ProductLabels\LabelLibrary;
use App\Services\ProductLabels\LabelOneCBarcodes;
use App\Services\ProductLabels\LabelOneCFields;
use App\Services\ProductLabels\LabelOneCRead;
use App\Services\ProductLabels\LabelPdf;
use App\Services\ProductLabels\LabelPreview;
use App\Services\ProductLabels\LabelSync;
use DomainException;
use Illuminate\Http\Request;

class ProductLabelController extends Controller
{
    public function upload(Request $r)
    {
        app(LabelPreview::class)->authorize();
        $r->validate(['export' => 'required|file|max:2048', 'reviewed' => 'accepted', 'order' => 'nullable|integer']);
        try {
            $data = json_decode(file_get_contents($r->file('export')->getRealPath()), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new DomainException('Выгрузка должна содержать объект документа.');
            }
            $doc = app(LabelDocument::class)->save($data);
        } catch (\JsonException $e) {
            return back()->withErrors(['labels' => 'Нужна JSON-выгрузка по договору обмена этикеток, не произвольный XLS.']);
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }

        return redirect(ProductLabels::getUrl(['document' => $doc->id, 'order' => $r->input('order')]));
    }

    public function reference(Request $r, OneCReference $reference)
    {
        app(LabelPreview::class)->authorize();
        abort_unless($reference->kind === 'order', 404);
        try {
            $doc = app(LabelDocument::class)->save(app(LabelOneCRead::class)->fromReference($reference));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }

        return redirect(ProductLabels::getUrl(['document' => $doc->id, 'order' => $r->input('order')]));
    }

    public function lookup(Request $r)
    {
        try {
            $task = app(LabelOneCRead::class)->lookup($r->all());

            return redirect(ProductLabels::getUrl(['order' => $r->integer('order') ?: null, 'task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function read(Request $r)
    {
        try {
            $task = app(LabelOneCRead::class)->request($r->all());

            return redirect(ProductLabels::getUrl(['task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function readBarcodes(Request $r)
    {
        $v = $r->validate(['item_key' => 'required|uuid', 'metadata' => 'required|integer']);
        try {
            $task = app(LabelOneCBarcodes::class)->request($v['item_key'], OneCAgentTask::findOrFail($v['metadata']));

            return redirect(ProductLabels::getUrl(['task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()])->with('label_barcode_error', $e->getMessage());
        }
    }

    public function metadata()
    {
        try {
            $task = app(LabelOneCRead::class)->metadata();

            return redirect(ProductLabels::getUrl(['task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function raw(OneCAgentTask $task)
    {
        app(LabelPreview::class)->authorize();
        abort_unless($task->created_by === auth()->id() && data_get($task->payload, 'product_labels') === true, 403);
        $part = ODataReadTaskHandler::part($task, 'label_orders');
        abort_unless($part['code'] === 200, 409);
        foreach ($part['json']['value'] ?? [] as $row) {
            app(LabelPreview::class)->authorizeDocumentKey((string) ($row['Ref_Key'] ?? ''));
            app(LabelOneCRead::class)->authorizeRelatedOrders($row);
        }

        return response($part['raw'], 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="onec-label-source.json"', 'Cache-Control' => 'no-store']);
    }

    public function issue(Request $r, ProductLabelDocument $document)
    {
        $v = $r->validate(['fingerprint' => 'required|string|size:64', 'format' => 'required|in:40x42,70x100', 'dpi' => 'required|in:203,300,600', 'selected' => 'required|array|min:1|max:200', 'selected.*' => 'required|string|max:60', 'order' => 'nullable|integer', 'reprint_of' => 'nullable|integer', 'nonce' => 'required|uuid', 'reviewed' => 'accepted']);
        try {
            $batch = app(LabelPreview::class)->issue($document, empty($v['order']) ? null : Order::findOrFail($v['order']), $v);

            return redirect(ProductLabels::getUrl(['document' => $document->id, 'batch' => $batch->id, 'format' => $batch->format, 'dpi' => $batch->dpi, 'order' => $batch->order_id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function pdf(ProductLabelBatch $batch)
    {
        app(LabelPreview::class)->authorize($batch->order_id ? Order::findOrFail($batch->order_id) : null);
        abort_unless($batch->user_id === auth()->id(), 403);
        $p = app(LabelPreview::class)->inspect(ProductLabelDocument::findOrFail($batch->document_id), $batch->order_id ? Order::findOrFail($batch->order_id) : null, $batch->format, $batch->dpi);
        if (! app(LabelSync::class)->printable($batch)) {
            return response('Нужна новая проверка 1С перед печатью. Вернитесь к комплекту и нажмите «Перечитать 1С перед печатью».', 409)->header('Cache-Control', 'no-store');
        }
        if (! hash_equals((string) $batch->verified_fingerprint, $p['fingerprint'])) {
            return response('Данные изменились. Обновите предпросмотр перед печатью.', 409)->header('Cache-Control', 'no-store');
        }

        return response(app(LabelPdf::class)->render($batch), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="product-labels-'.$batch->id.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function details(Request $r, OneCAgentTask $task)
    {
        $v = $r->validate(['metadata' => 'required|integer', 'document_key' => 'required|uuid']);
        try {
            $next = app(LabelOneCRead::class)->details($task, OneCAgentTask::findOrFail($v['metadata']), $v['document_key']);

            return redirect(ProductLabels::getUrl(['order' => $r->integer('order') ?: null, 'task' => $next->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function template(Request $r, OneCAgentTask $task)
    {
        $v = $r->validate(['template_key' => 'required|uuid']);
        try {
            $next = app(LabelOneCRead::class)->withTemplate($task, $v['template_key']);

            return redirect(ProductLabels::getUrl(['order' => $r->integer('order') ?: null, 'task' => $next->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function consume(OneCAgentTask $task, Request $r)
    {
        try {
            $doc = app(LabelDocument::class)->save(app(LabelOneCRead::class)->fromTask($task), $task);

            return redirect(ProductLabels::getUrl(['order' => $r->integer('order') ?: null, 'document' => $doc->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function fieldMap(Request $r)
    {
        $v = $r->validate(['mapping' => 'required|json', 'reviewed' => 'accepted']);
        try {
            app(LabelOneCFields::class)->saveMap(json_decode($v['mapping'], true, 32, JSON_THROW_ON_ERROR));

            return back()->with('label_notice', 'Карта GUID полей сохранена. Перечитайте 1С; значения локально не менялись.');
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function completeLine(Request $r, ProductLabelDocument $document)
    {
        $v = $r->validate([
            'line' => 'required|string|max:60', 'template' => 'required|string|size:64',
            'fingerprint' => 'required|string|size:64', 'nonce' => 'required|uuid',
            'title' => 'required|string|max:65', 'spec' => 'required|string|max:90',
            'purpose' => 'required|string|max:150', 'warranty' => 'required|string|max:80',
            'source' => 'required|url:https|max:110', 'ferrit' => 'nullable|boolean', 'reviewed' => 'accepted',
            'order' => 'nullable|integer', 'format' => 'required|in:40x42,70x100', 'dpi' => 'required|in:203,300,600',
        ]);
        try {
            $order = empty($v['order']) ? null : Order::findOrFail($v['order']);
            app(LabelPreview::class)->authorize($order);
            if ($order && strtolower((string) $order->onec_order_guid) !== $document->document_key) {
                throw new DomainException('Заказ не соответствует документу 1С.');
            }
            $task = app(LabelLibrary::class)->save($document, $v);

            return redirect(ProductLabels::getUrl(['document' => $document->id, 'task' => $task->id, 'order' => $order?->id, 'format' => $v['format'], 'dpi' => $v['dpi']]));
        } catch (DomainException $e) {
            return back()->withInput()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function updateItem(Request $r, ProductLabelDocument $document)
    {
        $v = $r->validate(['item_key' => 'required|uuid', 'fingerprint' => 'required|string|size:64', 'values' => 'required|array|max:18', 'values.*' => 'nullable|string|max:500', 'proofs' => 'required|array|max:18', 'proofs.*' => 'nullable|string|max:250', 'nonce' => 'required|uuid', 'reviewed' => 'accepted']);
        try {
            $task = app(LabelSync::class)->propose($document, $v['item_key'], $v['values'], $v['proofs'], $v['fingerprint'], true, $v['nonce']);

            return redirect(ProductLabels::getUrl(['document' => $document->id, 'task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function registerBarcode(ProductLabelDocument $document, Request $r)
    {
        $v = $r->validate(['key' => 'required|uuid', 'ean' => 'required|string|regex:/^[0-9]{13}$/D', 'fingerprint' => 'required|string|size:64', 'reviewed' => 'accepted']);
        try {
            $task = app(\App\Services\Integrations\OneCBridge\UnitBarcodeHandler::class)->register($document, $v['key'], $v['ean'], $v['fingerprint']);

            return redirect(ProductLabels::getUrl(['document' => $document->id, 'task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function refreshDocument(ProductLabelDocument $document, Request $r)
    {
        try {
            $task = app(LabelSync::class)->refresh($document);

            return redirect(ProductLabels::getUrl(['format' => $r->input('format', '40x42'), 'dpi' => $r->integer('dpi', 300), 'order' => $r->integer('order') ?: null, 'document' => $document->id, 'task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function reverify(ProductLabelBatch $batch)
    {
        app(LabelPreview::class)->authorize();
        abort_unless($batch->user_id === auth()->id(), 403);
        try {
            app(LabelSync::class)->verify($batch, ProductLabelDocument::findOrFail($batch->document_id));

            return redirect(ProductLabels::getUrl(['order' => $batch->order_id, 'document' => $batch->document_id, 'batch' => $batch->id, 'format' => $batch->format, 'dpi' => $batch->dpi, 'order' => $batch->order_id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function readCard(Request $r)
    {
        app(LabelCardRepair::class)->authorize();
        $v = $r->validate(['keys' => 'required|array', 'keys.*' => 'required|uuid', 'repair_task' => 'nullable|integer']);
        try {
            $repair = empty($v['repair_task']) ? null : OneCAgentTask::findOrFail($v['repair_task']);
            if ($repair) {
                abort_unless($repair->created_by === auth()->id() && $repair->type === LabelCardRepairTaskHandler::TYPE && $repair->status === OneCAgentTask::DONE, 403);
                $original = OneCAgentTask::findOrFail($repair->payload['source_task']);
                $v['keys'] = $original->payload['keys'];
            }
            $task = app(LabelCardRepair::class)->request($v['keys']);
            if ($repair) {
                $task->update(['payload' => $task->payload + ['repair_task' => $repair->id]]);
            }

            return redirect(ProductLabels::getUrl(['task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function repairCard(Request $r, OneCAgentTask $task)
    {
        app(LabelCardRepair::class)->authorize();
        $v = $r->validate(['proposal' => 'required|json|max:16000', 'reviewed' => 'accepted', 'nonce' => 'required|uuid']);
        try {
            $p = json_decode($v['proposal'], true, 32, JSON_THROW_ON_ERROR);
            $next = app(LabelCardRepair::class)->propose($task, $p['values'] ?? [], $p['proofs'] ?? [], $v['nonce'], true);

            return redirect(ProductLabels::getUrl(['task' => $next->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function cardPdf(OneCAgentTask $task)
    {
        try {
            $repair = OneCAgentTask::findOrFail($task->payload['repair_task'] ?? 0);
            $pdf = app(LabelCardRepair::class)->pdf($task, $repair);

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="onec-card-70x100.pdf"', 'Cache-Control' => 'private, no-store']);
        } catch (DomainException $e) {
            return response($e->getMessage(), 409)->header('Cache-Control', 'no-store');
        }
    }
}

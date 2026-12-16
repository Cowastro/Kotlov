<?php

namespace App\Http\Controllers;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\ProductLabels\LabelDocument;
use App\Services\ProductLabels\LabelOneCRead;
use App\Services\ProductLabels\LabelPdf;
use App\Services\ProductLabels\LabelPreview;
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

    public function read(Request $r)
    {
        try {
            $task = app(LabelOneCRead::class)->request($r->all());

            return redirect(ProductLabels::getUrl(['task' => $task->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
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
        }

        return response($part['raw'], 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="onec-label-source.json"', 'Cache-Control' => 'no-store']);
    }

    public function issue(Request $r, ProductLabelDocument $document)
    {
        $v = $r->validate(['fingerprint' => 'required|string|size:64', 'format' => 'required|in:40x42,70x100', 'dpi' => 'required|in:203,300,600', 'selected' => 'required|array|min:1|max:200', 'selected.*' => 'required|string|max:60', 'order' => 'nullable|integer', 'reprint_of' => 'nullable|integer', 'nonce' => 'required|uuid', 'reviewed' => 'accepted']);
        try {
            $batch = app(LabelPreview::class)->issue($document, empty($v['order']) ? null : Order::findOrFail($v['order']), $v);

            return redirect()->route('product-labels.pdf', $batch);
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function pdf(ProductLabelBatch $batch)
    {
        app(LabelPreview::class)->authorize($batch->order_id ? Order::findOrFail($batch->order_id) : null);
        abort_unless($batch->user_id === auth()->id(), 403);
        $p = app(LabelPreview::class)->inspect(ProductLabelDocument::findOrFail($batch->document_id), $batch->order_id ? Order::findOrFail($batch->order_id) : null, $batch->format, $batch->dpi);
        if (! hash_equals($batch->fingerprint, $p['fingerprint'])) {
            return response('Данные изменились. Обновите предпросмотр перед печатью.', 409)->header('Cache-Control', 'no-store');
        }

        return response(app(LabelPdf::class)->render($batch), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="product-labels-'.$batch->id.'.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function details(Request $r, OneCAgentTask $task)
    {
        $v = $r->validate(['metadata' => 'required|integer', 'document_key' => 'required|uuid']);
        try {
            $next = app(LabelOneCRead::class)->details($task, OneCAgentTask::findOrFail($v['metadata']), $v['document_key']);

            return redirect(ProductLabels::getUrl(['task' => $next->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }

    public function consume(OneCAgentTask $task)
    {
        try {
            $doc = app(LabelDocument::class)->save(app(LabelOneCRead::class)->fromTask($task));

            return redirect(ProductLabels::getUrl(['document' => $doc->id]));
        } catch (DomainException $e) {
            return back()->withErrors(['labels' => $e->getMessage()]);
        }
    }
}

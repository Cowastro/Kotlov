<?php

namespace App\Services\Integrations\OneCBridge;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\ProductLabelDocument;
use App\Models\User;
use App\Services\ProductLabels\LabelBarcode;
use App\Services\ProductLabels\LabelSync;
use DomainException;
use Illuminate\Support\Str;

final class UnitBarcodeHandler implements OneCAgentTaskHandler
{
    public const TYPE = 'onec_unit_barcode';

    public function label(): string
    {
        return 'Регистрация штрихкода штуки в 1С';
    }

    public function register(ProductLabelDocument $doc, string $key, string $ean, string $fingerprint): OneCAgentTask
    {
        $actor = auth()->user();
        abort_unless($actor?->isAdmin(), 403);
        $source = app(LabelSync::class)->source($doc, $actor);
        if (! hash_equals($doc->fingerprint, $fingerprint) || $source->status !== OneCAgentTask::DONE ||
            ! $source->finished_at || $source->finished_at->lt(now()->subMinutes(15))) {
            throw new DomainException('Обновите документ из 1С.');
        }
        app(LabelBarcode::class)->layout($ean, 'EAN13', 300, '40x42');
        $line = collect($doc->snapshot['lines'])->firstWhere('item_key', $key);
        $item = collect(ODataReadTaskHandler::part($source, 'label_items')['json']['value'] ?? [])->firstWhere('Ref_Key', $key);
        if (! $line || ! $item || ! Str::isUuid($key) || $key === OneCReferences::ZERO || $ean === '0000000000000' ||
            $line['characteristic_key'] !== OneCReferences::ZERO || $line['package_key'] !== OneCReferences::ZERO ||
            $line['unit'] !== 'шт' || ! empty($line['barcode']['code']) || blank($line['article']) ||
            ($item['Артикул'] ?? null) !== $line['article'] || ($item['ИспользоватьУпаковки'] ?? null) !== false ||
            ($item['ИспользованиеХарактеристик'] ?? null) !== 'НеИспользовать' ||
            ! preg_match('~^[a-zA-Z0-9+/]+=*$~D', $item['DataVersion'] ?? '')) {
            throw new DomainException('Нужна актуальная штучная карточка без кода, упаковок и характеристик.');
        }

        return app(OneCAgentTasks::class)->enqueue(self::TYPE, null, 'Штрихкод штуки '.$ean, $actor, [
            'document_id' => $doc->id, 'product_labels' => true, 'approved_by' => $actor->id,
            'item_key' => $key, 'article' => $line['article'], 'ean' => $ean, 'version' => $item['DataVersion'],
        ]);
    }

    public function lines(OneCAgentTask $task): array
    {
        $p = $task->payload;

        return [implode('|', ['ean13', $p['item_key'], $p['ean'], base64_encode($p['article']), $p['version']])];
    }

    public function claimed(OneCAgentTask $task): void
    {
        $actor = User::find($task->created_by);
        if (! $actor?->is_active || ! $actor->isAdmin() || $task->created_by !== ($task->payload['approved_by'] ?? null)
            || $task->created_at->lt(now()->subMinutes(15))) {
            $task->update(['status' => OneCAgentTask::FAILED, 'finished_at' => now(), 'error' => 'Повторите подтверждение штрихкода.']);
        }
    }

    public function finished(OneCAgentTask $task, array $result): ?string
    {
        if (! $result['ok']) {
            return 'Регистрация не подтверждена. Перечитайте 1С.';
        }
        if (($result['data']['item_key'] ?? null) !== $task->payload['item_key'] ||
            ($result['data']['barcode'] ?? null) !== $task->payload['ean']) {
            throw new DomainException('Нет точного подтверждения штрихкода товара.');
        }
        app(LabelSync::class)->afterUpdate($task);

        return 'Штрихкод подтверждён. Запрошено обновление документа.';
    }

    public function requeued(OneCAgentTask $task): void {}

    public function cancelled(OneCAgentTask $task): void {}

    public function url(OneCAgentTask $task): ?string
    {
        return ProductLabels::getUrl(['task' => $task->id, 'document' => $task->payload['document_id']]);
    }
}

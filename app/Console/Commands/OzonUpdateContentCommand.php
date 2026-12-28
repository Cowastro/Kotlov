<?php

namespace App\Console\Commands;

use App\Services\Marketplaces\Ozon\OzonCatalog;
use App\Services\Marketplaces\Ozon\OzonClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Pictures and the rich description of a card that is already on Ozon («content» in ozon_products.json).
 * Price, stock and the other characteristics are not sent; the characteristics are compared before and after.
 *
 *   php artisan ozon:update-content --offer=KOTLOV-040163
 *   php artisan ozon:update-content --offer=KOTLOV-040163 --apply
 */
class OzonUpdateContentCommand extends Command
{
    protected $signature = 'ozon:update-content {--offer= : Offer id (article)} {--apply : Send to Ozon}';

    protected $description = 'Send the pictures and the rich description of a listed card to Ozon';

    public function handle(OzonCatalog $catalog, OzonClient $client): int
    {
        $offerId = (string) $this->option('offer');
        $id = preg_replace('/[^A-Za-z0-9_-]/', '_', $offerId) ?: 'none';
        $problem = function (string $text) use ($id): int {
            $this->line('audit.ozon_content.problem='.$id.':'.(Str::slug(Str::limit($text, 200, '')) ?: 'none'));
            $this->warn($text);

            return self::FAILURE;
        };
        try {
            $content = $catalog->all()[$offerId]['content'] ?? null;
            if (empty($content['images']) || empty($content['rich'])) {
                return $problem('no content');
            }
            $product = collect($client->products([$offerId]))->firstWhere('offer_id', $offerId);
            if (! $product) {
                return $problem('not on ozon');
            }
            foreach ($content['images'] as $image) {
                $answer = Http::timeout(20)->get($image);
                if (! $answer->successful() || ! str_starts_with($answer->header('Content-Type'), 'image/')) {
                    return $problem('image '.basename($image));
                }
            }
            $rich = collect($client->attributes((int) $product['description_category_id'], (int) $product['type_id']))->firstWhere('name', 'Rich-контент JSON');
            if (! $rich) {
                return $problem('no rich attribute');
            }
            $before = $client->productAttributes($offerId);
            if ($before === []) {
                return $problem('no current attributes');
            }
            $this->line('metric.ozon_content.attributes='.count($before));
            $this->line('metric.ozon_content.images='.count($content['images']));
            $this->line('audit.ozon_content.item='.$id.':ready');
            if (! $this->option('apply')) {
                $this->rating($client, $product);

                return self::SUCCESS;
            }

            $task = $client->updateAttributes($offerId, [['complex_id' => 0, 'id' => (int) $rich['id'], 'values' => [['value' => $this->rich($content['rich'])]]]]);
            $this->wait($client, $task, $offerId);
            $after = $client->productAttributes($offerId);
            foreach ($before as $attribute => $values) {
                // Ozon returns several values (two colours) in any order.
                if ((int) $attribute !== (int) $rich['id'] && collect($after[$attribute] ?? [])->sort()->values()->all() !== collect($values)->sort()->values()->all()) {
                    return $problem('lost '.$attribute);
                }
            }
            $this->wait($client, $client->importPictures($offerId, array_values($content['images'])), $offerId);
            $this->line('audit.ozon_content.item='.$id.':sent');
            $now = collect($client->products([$offerId]))->firstWhere('offer_id', $offerId);
            if ((float) ($now['price'] ?? 0) !== (float) ($product['price'] ?? 0)) {
                return $problem('price changed');
            }
            $this->rating($client, $product);
        } catch (Throwable $e) {
            report($e);

            return $problem($e->getMessage());
        }

        return self::SUCCESS;
    }

    private function wait(OzonClient $client, int $task, string $offerId): void
    {
        for ($i = 0; $i < 12; $i++) {
            Sleep::for(5)->seconds();
            $row = collect($client->importInfo($task))->firstWhere('offer_id', $offerId);
            $status = (string) ($row['status'] ?? 'pending');
            if (in_array($status, ['imported', 'skipped'], true)) {
                return;
            }
            if ($status !== 'pending') {
                throw new RuntimeException('Ozon не принял изменения: '.data_get($row, 'errors.0.message', data_get($row, 'errors.0.code', $status)));
            }
        }

        throw new RuntimeException('Ozon долго обрабатывает изменения.');
    }

    /** @param  array<string, mixed>  $product */
    private function rating(OzonClient $client, array $product): void
    {
        $rating = $client->contentRating((int) ($product['sku'] ?? 0));
        if ($rating !== null) {
            $this->line('metric.ozon_content.rating='.(int) round($rating));
        }
    }

    /** @param  list<array{title: string, lines: list<string>}>  $sections */
    private function rich(array $sections): string
    {
        $style = ['align' => 'left', 'color' => 'color1'];

        return json_encode(['content' => array_map(fn (array $section, int $i): array => [
            'widgetName' => 'raTextBlock', 'theme' => 'default', 'padding' => 'type2', 'gapSize' => 'm',
            'title' => ['content' => [$section['title']], 'size' => $i === 0 ? 'size5' : 'size4'] + $style,
            'text' => ['content' => $section['lines'], 'size' => 'size2'] + $style,
        ], $sections, array_keys($sections)), 'version' => 0.3], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

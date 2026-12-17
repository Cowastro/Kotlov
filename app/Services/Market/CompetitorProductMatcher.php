<?php

namespace App\Services\Market;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Matches a competitor's product name to one of our cards of the same brand.
 *
 * Deterministic first: the model numbers (every token with a digit) must be identical, the remaining words
 * decide between candidates. Only when two of our cards stay equally close does DeepSeek pick one (or none),
 * within a per-run budget. Anything still ambiguous is skipped — a wrong match is worse than a missing one.
 */
class CompetitorProductMatcher
{
    public const EXACT = 0.9;

    public const AI = 0.75;

    private const MIN_SCORE = 0.34;

    private const MIN_LEAD = 0.12;

    private const STOPWORDS = [
        'для', 'с', 'со', 'и', 'в', 'на', 'из', 'под', 'без', 'от', 'по', 'к', 'мм', 'шт', 'руб',
        'котел', 'котлы', 'газовый', 'газовая', 'настенный', 'напольный', 'каминная', 'топка', 'печь', 'камин',
        'насос', 'насосная', 'станция', 'бойлер', 'водонагреватель', 'радиатор', 'кондиционер',
        'электрический', 'электрокотел', 'твердотопливный', 'отопительная', 'отопительный', 'банная',
        'дымоход', 'труба', 'бак', 'группа', 'комплект', 'модель', 'серия',
    ];

    private int $aiBudget;

    public function __construct(int $aiBudget = 15)
    {
        $this->aiBudget = $aiBudget;
    }

    /**
     * @param  Collection<int, Product>  $candidates  our active cards of the same brand
     * @return array{product: Product, confidence: float, method: string}|null
     */
    public function match(string $competitorName, Collection $candidates, string $brand = ''): ?array
    {
        $theirs = $this->tokens($competitorName, $brand);
        if ($theirs['numbers'] === []) {
            return null;
        }

        $scored = $candidates
            ->map(function (Product $product) use ($theirs, $brand): ?array {
                $ours = $this->tokens((string) $product->name, $brand);
                if ($ours['numbers'] !== $theirs['numbers']) {
                    return null;
                }

                return ['product' => $product, 'score' => $this->similarity($theirs['words'], $ours['words'])];
            })
            ->filter()
            ->sortByDesc('score')
            ->values();

        if ($scored->isEmpty()) {
            return null;
        }
        $best = $scored[0];
        $second = $scored[1] ?? null;
        if ($best['score'] >= self::MIN_SCORE && (! $second || $best['score'] - $second['score'] >= self::MIN_LEAD)) {
            return ['product' => $best['product'], 'confidence' => self::EXACT, 'method' => 'name_model'];
        }

        return $this->aiPick($competitorName, $scored->take(4)->pluck('product'));
    }

    /** @return array{numbers: list<string>, words: list<string>} */
    public function tokens(string $name, string $brand = ''): array
    {
        $text = Str::lower(str_replace(['ё', 'Ё'], 'е', $name));
        foreach (preg_split('/[\s\-]+/u', Str::lower($brand)) ?: [] as $brandWord) {
            if (mb_strlen($brandWord) >= 2) {
                $text = preg_replace('/(?<![\p{L}\d])'.preg_quote($brandWord, '/').'(?![\p{L}\d])/u', ' ', $text) ?? $text;
            }
        }
        // «24 кВт», «24квт», «LB-700» → separate the unit and keep the number with its letters.
        $text = preg_replace('/(\d)[,.](\d)/u', '$1.$2', $text) ?? $text;
        // Sizes: «1200х800», «1200 x 800», «1200*800», «1200×800» are the same model.
        $text = preg_replace('/(\d)\s*[xх×*]\s*(?=\d)/u', '$1x', $text) ?? $text;
        $parts = preg_split('/[^\p{L}\d.]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $numbers = [];
        $words = [];
        foreach ($parts as $part) {
            $part = trim($part, '.');
            if ($part === '') {
                continue;
            }
            if (preg_match('/\d/u', $part)) {
                $numbers[] = preg_replace('/(квт|kw|вт|w|л|l|мм|mm|м3|м)$/u', '', $part) ?: $part;
            } elseif (mb_strlen($part) >= 2 && ! in_array($part, self::STOPWORDS, true)) {
                $words[] = $part;
            }
        }
        // A lone digit («2 стекла» vs «два стекла») is wording, not the model number.
        $numbers = array_values(array_unique(array_filter($numbers, fn (string $value): bool => $value !== '' && ! preg_match('/^\d$/u', $value))));
        sort($numbers);

        return ['numbers' => $numbers, 'words' => array_values(array_unique($words))];
    }

    /** @param list<string> $a @param list<string> $b */
    private function similarity(array $a, array $b): float
    {
        if ($a === [] && $b === []) {
            return 1.0;
        }
        $stem = fn (string $word): string => mb_substr($word, 0, max(3, mb_strlen($word) - 2));
        $a = array_unique(array_map($stem, $a));
        $b = array_unique(array_map($stem, $b));
        $union = count(array_unique([...$a, ...$b]));

        return $union === 0 ? 0.0 : count(array_intersect($a, $b)) / $union;
    }

    /**
     * @param  Collection<int, Product>  $candidates
     * @return array{product: Product, confidence: float, method: string}|null
     */
    private function aiPick(string $competitorName, Collection $candidates): ?array
    {
        $key = trim((string) config('services.ai.api_key', ''));
        $url = trim((string) config('services.ai.api_url', ''));
        if ($this->aiBudget <= 0 || $key === '' || $url === '' || $candidates->count() < 2) {
            return null;
        }
        $this->aiBudget--;

        $list = $candidates->map(fn (Product $product): string => $product->id.': '.$product->name)->implode("\n");
        $prompt = "Товар у конкурента: «{$competitorName}».\nНаши карточки:\n{$list}\n"
            .'Какая наша карточка — точно тот же товар (та же модель, исполнение, сторона, цвет, комплектация)? '
            .'Ответь только числом id или словом none, если точного совпадения нет.';

        try {
            $client = Http::withToken($key)->acceptJson()->timeout(20);
            $proxy = trim((string) config('services.ai.proxy', ''));
            if ($proxy !== '') {
                $client = $client->withOptions(['proxy' => $proxy]);
            }
            $answer = trim((string) data_get($client->post($url, [
                'model' => (string) config('services.ai.model', 'deepseek-chat'),
                'temperature' => 0,
                'max_tokens' => 10,
                'stream' => false,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ])->json(), 'choices.0.message.content', ''));
        } catch (Throwable) {
            return null;
        }

        $id = preg_match('/^\d+$/', $answer) ? (int) $answer : 0;
        $product = $candidates->first(fn (Product $product): bool => (int) $product->id === $id);

        return $product ? ['product' => $product, 'confidence' => self::AI, 'method' => 'name_ai'] : null;
    }
}

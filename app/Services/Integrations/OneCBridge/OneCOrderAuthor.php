<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCReference;
use App\Models\User;
use DomainException;

final class OneCOrderAuthor
{
    public function key(?User $actor): string
    {
        $words = $this->words($actor?->name ?? '');
        $matches = count($words) < 2 ? collect() : OneCReference::query()
            ->where('kind', 'user')->where('deletion_mark', false)->where('is_folder', false)->get()
            ->filter(fn (OneCReference $reference): bool => array_diff($words, $this->words($reference->description)) === []);
        if ($matches->count() !== 1) {
            throw new DomainException('Не удалось однозначно определить автора '.($actor?->name ?? '').' в 1С. Проверьте имя пользователя и справочник пользователей 1С; чужой автор не подставляется.');
        }

        return $matches->sole()->ref_key;
    }

    private function words(string $name): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', str_replace('ё', 'е', mb_strtolower(trim($name))), -1, PREG_SPLIT_NO_EMPTY);
    }
}

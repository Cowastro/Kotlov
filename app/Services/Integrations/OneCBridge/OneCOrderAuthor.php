<?php

namespace App\Services\Integrations\OneCBridge;

use App\Models\OneCReference;
use App\Models\User;
use DomainException;

final class OneCOrderAuthor
{
    public function key(?User $actor, ?string $missingManagerKey = null): string
    {
        if (filled($actor?->onec_user_key)) {
            $reference = OneCReference::query()->where('kind', 'user')->where('ref_key', $actor->onec_user_key)
                ->where('deletion_mark', false)->where('is_folder', false)->first();
            if (! $reference) {
                throw new DomainException('Привязанный пользователь 1С недоступен. Проверьте поле «Пользователь в 1С» в карточке сотрудника; чужой автор не подставляется.');
            }

            return $reference->ref_key;
        }

        $words = $this->words($actor?->name ?? '');
        $matches = count($words) < 2 ? collect() : OneCReference::query()
            ->where('kind', 'user')->where('deletion_mark', false)->where('is_folder', false)->get()
            ->filter(fn (OneCReference $reference): bool => array_diff($words, $this->words($reference->description)) === []);
        if ($matches->isEmpty() && filled($missingManagerKey)) {
            return $this->key((new User)->forceFill(['onec_user_key' => $missingManagerKey]));
        }
        if ($matches->count() !== 1) {
            throw new DomainException('Не удалось однозначно определить автора '.($actor?->name ?? '').' в 1С. Администратору нужно выбрать «Пользователь в 1С» в карточке сотрудника; чужой автор не подставляется.');
        }

        return $matches->sole()->ref_key;
    }

    public function options(): array
    {
        return OneCReference::query()->where('kind', 'user')->where('deletion_mark', false)->where('is_folder', false)
            ->orderBy('description')->orderBy('ref_key')->get()
            ->mapWithKeys(fn (OneCReference $reference): array => [$reference->ref_key => $reference->description.' · '.$reference->ref_key])
            ->all();
    }

    private function words(string $name): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', str_replace('ё', 'е', mb_strtolower(trim($name))), -1, PREG_SPLIT_NO_EMPTY);
    }
}

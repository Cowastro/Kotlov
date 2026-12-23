<?php

namespace App\Filament\Resources\CrmMailThreads\Actions;

use Filament\Actions\ActionGroup;

final class MailRowActions extends ActionGroup
{
    protected function resolveIsHidden(): bool
    {
        // Every row has at least one action (trash or restore). Check individual
        // permissions when opening the menu and again on action execution.
        return $this->baseIsHidden();
    }

    public function toEmbeddedHtml(): string
    {
        $id = (int) $this->getRecord()->getKey();

        return view('filament.resources.crm-mail-threads.row-actions', [
            'id' => $id,
            'trigger' => $this->toTriggerHtml(),
            'actions' => $this->getLivewire()->openMailMenu === $id ? $this->getActions() : null,
        ])->render();
    }
}

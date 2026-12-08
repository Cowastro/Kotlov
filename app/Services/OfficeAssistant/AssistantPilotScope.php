<?php

namespace App\Services\OfficeAssistant;

use App\Models\CrmMailMessage;
use Illuminate\Container\Attributes\Singleton;
use RuntimeException;

/** In-process permission for exactly one reserved incoming message, never a global resume. */
#[Singleton]
final class AssistantPilotScope
{
    private ?CrmMailMessage $message = null;

    private ?int $entryId = null;

    public function active(): bool
    {
        return $this->message !== null;
    }

    public function message(int $id): bool
    {
        return $this->message?->id === $id;
    }

    public function thread(int $id): bool
    {
        return $this->message?->thread_id === $id;
    }

    public function entryId(): ?int
    {
        return $this->entryId;
    }

    public function within(CrmMailMessage $message, int $entryId, callable $work): mixed
    {
        if ($this->active()) {
            throw new RuntimeException('Nested pilot processing is forbidden.');
        }
        $this->message = $message;
        $this->entryId = $entryId;
        try {
            return $work();
        } finally {
            $this->message = null;
            $this->entryId = null;
        }
    }
}

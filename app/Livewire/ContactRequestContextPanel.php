<?php

namespace App\Livewire;

use App\Models\ContactRequest;
use App\Services\Crm\ContactRequestContext;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Independent child: parent chat polling must not repeat contact/order lookups. */
class ContactRequestContextPanel extends Component
{
    #[Locked]
    public int $contactRequestId;

    public function render(): View
    {
        $lead = ContactRequest::findOrFail($this->contactRequestId);

        return view('filament.contact-requests.context-panel', [
            'context' => app(ContactRequestContext::class)->inspect($lead, auth()->user()),
        ]);
    }
}

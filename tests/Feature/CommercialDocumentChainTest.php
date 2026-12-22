<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Models\CommercialDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CommercialDocumentChainTest extends TestCase
{
    use RefreshDatabase;

    public function test_quote_shows_each_invoice_and_only_its_linked_orders_and_contracts(): void
    {
        $user = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $fields = ['status' => 'draft', 'manager_id' => $user->id, 'client_name' => 'Тест', 'currency' => 'BYN'];
        $quote = CommercialDocument::create(['type' => 'quote'] + $fields);
        $first = $quote->derivedDocuments()->create(['type' => 'invoice'] + $fields);
        $second = $quote->derivedDocuments()->create(['type' => 'invoice'] + $fields);
        $other = CommercialDocument::create(['type' => 'invoice'] + $fields);
        $first->forceFill(['onec_invoice_number' => 'УТ-123456', 'onec_invoice_guid' => fake()->uuid(),
            'onec_invoice_state' => ['matches' => true, 'deleted' => false, 'posted' => true,
                'order_state' => ['ПроцентОплаты' => 50, 'Состояние' => 'ВПроцессеОтгрузки']]])->save();
        $contract = $first->contracts()->create(['terms_snapshot' => [], 'status' => 'generated',
            'buyer_snapshot' => [], 'seller_snapshot' => [], 'generated_pdf_path' => 'test.pdf']);
        Livewire::actingAs($user)->test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertSuccessful()->assertSee($first->number)->assertSee($second->number)
            ->assertSee($contract->number)->assertSee(route('admin.commercial-contracts.pdf', $contract), false)
            ->assertSee('УТ-123456')->assertSee('В процессе отгрузки')->assertSee('Оплата в 1С · 50%')
            ->assertSee('Не связан')->assertSee('Открыть счёт для работы с 1С')->assertDontSee($other->number);
        $task = \App\Models\OneCAgentTask::create(['type' => 'onec_order', 'subject_type' => $second->getMorphClass(),
            'subject_id' => $second->id, 'title' => 'Выгрузка', 'status' => 'queued', 'payload' => []]);
        Livewire::actingAs($user)->test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertSee('В очереди · задача №'.$task->id)->assertDontSee('Открыть счёт для работы с 1С');
        Livewire::actingAs($user)->test(ViewCommercialDocument::class, ['record' => $second->id])
            ->assertSuccessful()->assertSee(CommercialDocumentResource::getUrl('view', ['record' => $quote]), false)
            ->assertDontSee('УТ-123456')->assertDontSee($contract->number);
        $first->forceFill(['onec_invoice_number' => '           '])->save();
        Livewire::actingAs($user)->test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertSee('Без номера · '.$first->onec_invoice_guid);
    }
}

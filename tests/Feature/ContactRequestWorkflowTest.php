<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactRequests\Pages\ListContactRequests;
use App\Filament\Resources\ContactRequests\Pages\ViewContactRequest;
use App\Models\Category;
use App\Models\ContactRequest;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ContactRequestWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_request_does_not_change_its_status_and_shows_workflow_actions(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $request = ContactRequest::query()->create([
            'name' => 'Тестовый клиент',
            'phone' => '+375290000000',
            'message' => 'Нужна консультация',
            'status' => 'new',
        ]);

        $this->actingAs($admin);

        Livewire::test(ViewContactRequest::class, ['record' => $request->getRouteKey()])
            ->assertActionVisible('callClient')
            ->assertActionVisible('takeInWork')
            ->assertActionVisible('scheduleFollowUp')
            ->assertActionVisible('complete')
            ->assertActionVisible('manage');

        $this->assertSame('new', $request->fresh()->status);
    }

    public function test_card_shows_product_from_saved_callback_url_and_link_for_a_generic_page(): void
    {
        $category = Category::query()->create(['name' => 'Счётчики', 'slug' => 'request-meters']);
        Product::query()->create([
            'name' => 'Счётчик для заявки', 'slug' => 'request-meter', 'sku' => 'REQUEST-METER',
            'category_id' => $category->id, 'is_active' => true, 'price' => 100, 'images' => ['img/products/request-meter.jpg'],
        ]);
        $request = ContactRequest::query()->create([
            'name' => 'Быстрый обратный звонок', 'message' => 'Помогите с выбором',
            'status' => 'new', 'source' => 'quick_callback',
            'product_url' => 'https://kotlov.by/request-meters/request-meter',
        ]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));

        Livewire::test(ViewContactRequest::class, ['record' => $request->getRouteKey()])
            ->assertSee('Источник обращения')
            ->assertSee('Быстрый звонок за 5 минут')
            ->assertSee('Счётчик для заявки')
            ->assertSee('Открыть товар на сайте')
            ->assertSeeHtml('href="https://kotlov.by/request-meters/request-meter"');

        Livewire::test(ListContactRequests::class)
            ->assertCanSeeTableRecords([$request])
            ->assertSee('Счётчик для заявки')
            ->assertSeeHtml('src="/img/products/request-meter.jpg"')
            ->assertSee('Быстрый звонок за 5 минут')
            ->assertSeeHtml('href="https://kotlov.by/request-meters/request-meter"');

        $request->update(['product_url' => 'https://kotlov.by/request-meters']);
        Livewire::test(ViewContactRequest::class, ['record' => $request->getRouteKey()])
            ->assertSee('Товар не указан')
            ->assertSee('Открыть страницу обращения')
            ->assertDontSee('Открыть товар на сайте');

        $request->update(['product_url' => 'javascript:alert(123)']);
        Livewire::test(ViewContactRequest::class, ['record' => $request->getRouteKey()])
            ->assertDontSee('Открыть страницу обращения')
            ->assertDontSeeHtml('href="javascript:alert(123)"');
    }

    public function test_manager_can_take_request_in_work_and_becomes_responsible(): void
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $request = ContactRequest::query()->create([
            'name' => 'Клиент',
            'phone' => '+375290000001',
            'message' => 'Перезвоните',
            'status' => 'new',
        ]);

        $this->actingAs($manager);

        Livewire::test(ViewContactRequest::class, ['record' => $request->getRouteKey()])
            ->callAction('takeInWork')
            ->assertNotified('Обращение взято в работу');

        $request->refresh();

        $this->assertSame('in_progress', $request->status);
        $this->assertSame($manager->id, $request->responsible_user_id);
    }

    public function test_telegram_channel_lead_can_be_saved_without_a_phone(): void
    {
        $request = ContactRequest::query()->create([
            'name' => 'Сергей',
            'phone' => null,
            'message' => 'Искандер 14 есть в наличии?',
            'source' => 'telegram_channel',
            'status' => 'new',
        ]);

        $this->assertNull($request->phone);
        $this->assertSame('Telegram', ContactRequest::$sources[$request->source]);
        $this->assertDatabaseHas('contact_requests', [
            'id' => $request->id,
            'source' => 'telegram_channel',
            'phone' => null,
        ]);
    }
}

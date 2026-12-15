<?php

namespace Tests\Feature;

use App\Filament\Pages\LeadSourcesReport;
use App\Http\Middleware\CaptureLeadSource;
use App\Http\Middleware\ProtectPublicForm;
use App\Models\ContactRequest;
use App\Models\User;
use App\Support\LeadChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class LeadSourcesReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_touch_source_reaches_contact_request(): void
    {
        $this->withoutMiddleware(ProtectPublicForm::class);
        $cookie = CaptureLeadSource::COOKIE;

        $this->get('/partners')->assertCookieMissing($cookie);
        $this->get('/partners', ['Referer' => url('/catalog')])->assertCookieMissing($cookie);

        $landing = $this->get('/partners?gclid=abc123', ['Referer' => 'https://www.google.com/']);
        $landing->assertCookie($cookie);
        $value = $landing->getCookie($cookie)->getValue();
        $this->assertSame(['utm_source' => 'google', 'utm_medium' => 'cpc', 'referrer_host' => 'google.com'], json_decode($value, true));

        $this->withCookie($cookie, json_encode(['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'kotly-zima']))
            ->post(route('ask.store'), ['name' => 'Тест', 'phone' => '+375291234567', 'source' => 'quick_callback'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('contact_requests', ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'kotly-zima']);
    }

    public function test_channel_names(): void
    {
        $this->assertSame('Реклама Google', LeadChannel::of('google', 'cpc', null));
        $this->assertSame('Реклама Яндекс', LeadChannel::of('yandex', 'cpc', 'yandex.ru'));
        $this->assertSame('Instagram (social)', LeadChannel::of('instagram', 'social', null));
        $this->assertSame('Google — поиск', LeadChannel::of(null, null, 'google.by'));
        $this->assertSame('Google — поиск', LeadChannel::of(null, null, 'google.com.ua'));
        $this->assertSame('Яндекс — поиск', LeadChannel::of(null, null, 'ya.ru'));
        $this->assertSame('Соцсети: t.me', LeadChannel::of(null, null, 't.me'));
        $this->assertSame('Ссылка с сайта forum.by', LeadChannel::of(null, null, 'forum.by'));
        $this->assertSame(LeadChannel::NONE, LeadChannel::of(null, null, null));
    }

    public function test_report_groups_leads_by_channel(): void
    {
        ContactRequest::query()->insert([
            ['name' => 'A', 'phone' => '1', 'message' => '', 'status' => 'new', 'source' => 'quick_callback', 'city' => 'Минск', 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'zima', 'referrer_host' => null, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'B', 'phone' => '2', 'message' => '', 'status' => 'new', 'source' => 'product_page', 'city' => 'минск', 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'referrer_host' => 'google.by', 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'C', 'phone' => '3', 'message' => '', 'status' => 'new', 'source' => null, 'city' => null, 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'referrer_host' => null, 'created_at' => now()->subDays(60), 'updated_at' => now()],
        ]);

        $manager = User::factory()->create(['role' => 'admin']);
        $this->actingAs($manager);

        $page = Livewire::test(LeadSourcesReport::class)->assertOk()->instance();
        $rows = $page->channels()['rows']->keyBy('label');
        $this->assertSame(1, $rows['Реклама Google']['requests']);
        $this->assertSame(1, $rows['Google — поиск']['requests']);
        $this->assertFalse($rows->has(LeadChannel::NONE));
        $this->assertSame(['city' => 'Минск', 'total' => 2], $page->cities()->first());
        $this->assertSame('zima', $page->campaigns()->first()['campaign']);

        Livewire::test(LeadSourcesReport::class)->set('period', 90)->assertSee(LeadChannel::NONE)->assertSee('Быстрый звонок за 5 минут');
        $this->assertSame(1, DB::table('contact_requests')->whereNull('referrer_host')->whereNull('utm_source')->count());
    }
}

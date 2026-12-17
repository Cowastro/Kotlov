<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\PublicAiSelectionRun;
use App\Services\AiContentEnricher;
use App\Services\PublicAiPhotoRecognition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicAiPhotoSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai.api_key' => 'test-key', 'services.ai.api_url' => 'https://deepseek.test/v1/chat/completions']);
        // The follow-up intent analysis is not under test here.
        $this->mock(AiContentEnricher::class)->shouldReceive('isAvailable')->andReturn(false);
    }

    public function test_gas_boiler_nameplate_becomes_replacement_parameters_and_finds_the_same_model(): void
    {
        $category = Category::query()->create(['slug' => 'gazovye', 'name' => 'Газовые котлы', 'is_active' => true]);
        $same = Product::query()->create([
            'category_id' => $category->id, 'name' => 'Газовый котёл BAXI ECO Four 24 F', 'slug' => 'baxi-eco-four-24-f',
            'sku' => 'BAXI-24', 'price' => 2100, 'currency' => 'BYN', 'is_active' => true, 'is_archived' => false,
        ]);

        $result = app(PublicAiPhotoRecognition::class)->interpret([
            'readable' => true, 'category' => 'boiler', 'device' => 'Газовый котёл двухконтурный',
            'brand' => 'BAXI', 'model' => 'ECO Four 24', 'fuel' => 'Газ', 'power_kw' => '24,0',
        ]);

        $this->assertTrue($result['recognized']);
        $this->assertSame('gas_boiler', $result['category']);
        $this->assertSame(['area' => '240'], $result['known']);
        $this->assertStringContainsString('BAXI ECO Four 24, 24 кВт', $result['label']);
        $this->assertStringStartsWith('По фото таблички', $result['intent']);
        $this->assertSame($same->id, $result['same_model']['id']);
    }

    public function test_pump_nameplate_fills_flow_head_and_purpose_and_rejects_implausible_numbers(): void
    {
        $result = app(PublicAiPhotoRecognition::class)->interpret([
            'readable' => true, 'category' => 'pump', 'brand' => 'Grundfos', 'model' => 'UPS 25-60',
            'purpose' => 'Отопление', 'head_m' => 6, 'flow_m3h' => 3.5, 'power_kw' => 9999, 'fuel' => '<script>',
        ]);

        $this->assertSame(['purpose' => 'Отопление', 'flow' => '3.5', 'head' => '6'], $result['known']);
        $this->assertStringNotContainsString('script', $result['label']);
        $this->assertNull($result['same_model']);
    }

    public function test_unreadable_photo_is_not_treated_as_recognised(): void
    {
        $service = app(PublicAiPhotoRecognition::class);

        $this->assertFalse($service->interpret(['readable' => false, 'brand' => 'BAXI'])['recognized']);
        $this->assertFalse($service->interpret(['readable' => true, 'category' => 'pump'])['recognized']);
    }

    public function test_photo_endpoint_sends_the_image_to_deepseek_and_continues_with_prefilled_questions(): void
    {
        Http::fake(['deepseek.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'readable' => true, 'category' => 'boiler', 'device' => 'Газовый котёл', 'brand' => 'Bosch',
            'model' => 'Gaz 6000 W 24', 'fuel' => 'Газ', 'power_kw' => 24,
        ], JSON_UNESCAPED_UNICODE)]]]])]);

        $response = $this->post(route('ai-selection.photo'), [
            'photo' => UploadedFile::fake()->image('plate.jpg', 2400, 1800),
            'page_url' => 'https://kotlov.by/',
        ], ['Accept' => 'application/json'])->assertOk();

        $response->assertJsonPath('category', 'gas_boiler')
            ->assertJsonPath('known.area', '240')
            ->assertJsonPath('recognized.label', 'Газовый котёл Bosch Gaz 6000 W 24, 24 кВт');
        $this->assertNotContains('area', array_column($response->json('questions'), 'key'));

        Http::assertSent(function (HttpRequest $request): bool {
            $image = data_get($request->data(), 'messages.0.content.1.image_url.url', '');
            $this->assertStringStartsWith('data:image/jpeg;base64,', $image);
            [$width] = getimagesizefromstring(base64_decode(substr($image, strlen('data:image/jpeg;base64,'))));
            $this->assertSame(1600, $width, 'Large photos are scaled down before sending.');

            return true;
        });

        $run = PublicAiSelectionRun::query()->findOrFail($response->json('run_id'));
        $this->assertStringStartsWith('По фото таблички', $run->intent);
        $this->assertSame('gas_boiler', $run->category);
        $this->assertSame(['area' => '240'], $run->answers);
    }

    public function test_photo_endpoint_explains_when_the_plate_cannot_be_read_and_validates_the_file(): void
    {
        Http::fake(['deepseek.test/*' => Http::response(['choices' => [['message' => ['content' => '{"readable":false}']]]])]);

        $this->post(route('ai-selection.photo'), ['photo' => UploadedFile::fake()->image('blur.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Не получилось прочитать табличку. Сфотографируйте её ближе и при хорошем свете или опишите задачу словами.');

        $this->post(route('ai-selection.photo'), ['photo' => UploadedFile::fake()->create('plate.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('errors.photo.0', 'Подойдёт фото в формате JPG, PNG или WEBP.');
        $this->assertSame(0, PublicAiSelectionRun::count());
    }

    public function test_selector_offers_photo_selection_in_menu_and_modal(): void
    {
        $html = view('partials.ai-product-selector')->render();

        $this->assertStringContainsString('data-photo-url', $html);
        $this->assertStringContainsString('data-ai-photo-open', $html);
        $this->assertStringContainsString('Подбор по фото таблички', $html);
        $this->assertStringContainsString('accept="image/*"', $html);
    }
}

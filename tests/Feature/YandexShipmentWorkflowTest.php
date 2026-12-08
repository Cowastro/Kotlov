<?php

namespace Tests\Feature;

use App\Filament\Resources\YandexShipments\Pages\CreateYandexShipment;
use App\Filament\Resources\YandexShipments\Pages\ViewYandexShipment;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Models\Order;
use App\Models\User;
use App\Models\VamExpressShipment;
use App\Models\YandexShipment;
use App\Services\Integrations\OneCBridge\OneCOrderStages;
use App\Services\Shipping\CarrierOrderProgress;
use App\Services\Shipping\EvropochtaOrderShipment;
use App\Services\Shipping\VamExpressOrderDelivery;
use App\Services\Shipping\YandexDeliveryException;
use App\Services\Shipping\YandexDeliverySettings;
use App\Services\Shipping\YandexShipmentPayload;
use App\Services\Shipping\YandexShipmentWorkflow;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class YandexShipmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/';

    private const CLAIM = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        app(YandexDeliverySettings::class)->save('private-yandex-test-token');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_quote_create_accept_pickup_delivery_are_separate_and_repeated_checks_do_not_duplicate_progress(): void
    {
        [$order,$actor] = $this->order();
        $stage = 'ready_for_approval';
        Http::fake(function ($request) use (&$stage) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (basename($path)) {
                'check-price' => Http::response(['price' => '12.360000', 'currency_rules' => ['code' => 'BYN']]),
                'create' => Http::response(['id' => self::CLAIM, 'status' => 'estimating', 'version' => 1]),
                'info' => Http::response($this->info($stage)),
                'accept' => Http::response(['id' => self::CLAIM, 'status' => 'accepted', 'version' => 1]),
                default => throw new \RuntimeException('Unexpected endpoint'),
            };
        });
        $w = app(YandexShipmentWorkflow::class);
        $shipment = $w->quote($order, $this->input($order), $actor);
        $this->assertSame('quoted', $shipment->status);
        $this->assertSame('12.36', $shipment->quote_price);
        $this->assertSame('courier', $order->fresh()->delivery_type);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('+375291234567', DB::table('yandex_shipments')->value('payload'));
        $this->assertArrayNotHasKey('payload', $shipment->toArray());
        $shipment = $w->create($shipment, $actor, true);
        $w->create($shipment, $actor, true);
        $this->assertSame('estimating', $shipment->status);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'claims/create?request_id='.$shipment->request_id)
            && $r['auto_accept'] === false && ! isset($r['route_points'][1]['payment_on_delivery'])
            && $r['route_points'][0]['contact']['phone'] === '+375445041140'
            && $r['route_points'][0]['contact']['email'] === 'info@kotlov.by'
            && $r['route_points'][0]['address']['coordinates'] === [27.694916, 53.822086]);
        $shipment = $w->refresh($shipment, $actor, true);
        $shipment = $w->accept($shipment, $actor, 1, '12.36');
        $order->refresh();
        $this->assertSame('processing', $order->status);
        $this->assertSame('yandex', $order->delivery_type);
        $this->assertSame('created', $order->carrier_stage);
        $w->accept($shipment, $actor, 1, '12.36');
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/claims/accept')));
        $stage = 'pickuped';
        $w->refresh($shipment, $actor, true);
        $order->refresh();
        $this->assertSame('shipped', $order->status);
        $this->assertSame('transit', $order->carrier_stage);
        $stage = 'delivered_finish';
        $w->refresh($shipment, $actor, true);
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertNull($shipment->fresh()->active_order_id);
        $history = $order->statusHistory()->count();
        $w->refresh($shipment, $actor, true);
        $this->assertSame($history, $order->statusHistory()->count());
    }

    public function test_unpaid_order_can_be_quoted_but_cannot_create_or_accept_a_delivery(): void
    {
        [$order,$actor] = $this->order();
        $order->update(['payment_status' => 'pending']);
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $shipment = $w->quote($order, $this->input($order), $actor);
        try {
            $w->create($shipment, $actor, true);
            $this->fail('Unpaid goods must not be sent');
        } catch (ValidationException) {
            Http::assertSentCount(1);
        }
        $this->assertNull($shipment->fresh()->claim_id);
    }

    public function test_create_timeout_reuses_identical_request_id_and_payload_even_if_order_was_changed_before_recovery(): void
    {
        [$order,$actor] = $this->order();
        $attempt = 0;
        $requests = [];
        Http::fake(function ($request) use (&$attempt, &$requests) {
            if (str_contains($request->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            $requests[] = ['url' => $request->url(), 'data' => $request->data()];
            if (++$attempt === 1) {
                throw new ConnectionException('private-yandex-test-token');
            }

            return Http::response(['id' => self::CLAIM, 'status' => 'estimating', 'version' => 1]);
        });
        $w = app(YandexShipmentWorkflow::class);
        $shipment = $w->quote($order, $this->input($order), $actor);
        try {
            $w->create($shipment, $actor, true);
            $this->fail('Timeout expected');
        } catch (YandexDeliveryException $error) {
            $this->assertStringNotContainsString('private-yandex-test-token', $error->getMessage());
        }
        $this->assertSame('create_uncertain', $shipment->fresh()->status);
        try {
            $w->quote($order, $this->input($order), $actor);
            $this->fail('Cannot replace uncertain request');
        } catch (ValidationException) {
        }
        $order->update(['customer_name' => 'Changed after timeout', 'status' => 'cancelled']);
        $w->create($shipment, $actor, true);
        $this->assertCount(2, $requests);
        $this->assertSame($requests[0]['url'], $requests[1]['url']);
        $this->assertSame($requests[0]['data'], $requests[1]['data']);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(self::CLAIM, $shipment->fresh()->claim_id);
    }

    public function test_changed_order_or_changed_offer_blocks_courier_call(): void
    {
        [$order,$actor] = $this->order();
        $price = '13.00';
        Http::fake(fn ($r) => str_contains($r->url(), 'check-price') ? Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]) : (str_contains($r->url(), '/create?') ? Http::response(['id' => self::CLAIM, 'status' => 'estimating', 'version' => 1]) : Http::response($this->info('ready_for_approval', $price))));
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        try {
            $w->accept($s, $actor, 1, '12.36');
            $this->fail('Price changed');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/accept'));
        $order->update(['total' => 76]);
        try {
            $w->accept($s, $actor, 1, '13.00');
            $this->fail('Order changed');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/accept'));
    }

    public function test_paid_cancellation_requires_new_approval_if_terms_changed_and_never_completes_order(): void
    {
        [$order,$actor] = $this->order();
        $state = 'free';
        $cancelled = false;
        Http::fake(function ($r) use (&$state, &$cancelled) {
            if (str_contains($r->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            if (str_contains($r->url(), '/create?')) {
                return Http::response(['id' => self::CLAIM, 'status' => 'ready_for_approval', 'version' => 1]);
            }
            if (str_contains($r->url(), '/cancel-info?')) {
                return Http::response(['cancel_state' => $state, 'price' => '5.00', 'currency' => 'BYN']);
            }
            if (str_contains($r->url(), '/cancel?')) {
                $cancelled = true;

                return Http::response(['id' => self::CLAIM, 'status' => 'cancelled_with_payment', 'version' => 1]);
            }

            return Http::response($this->info($cancelled ? 'cancelled_with_payment' : 'accepted'));
        });
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        $preview = $w->cancellation($s, $actor);
        $this->assertSame('free', $preview['state']);
        $state = 'paid';
        try {
            $w->cancel($s, $actor, 'free', '0.00');
            $this->fail('Cannot silently pay for cancellation');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/cancel?'));
        $w->cancellation($s, $actor);
        $w->cancel($s, $actor, 'paid', '5.00');
        $w->cancel($s, $actor, 'paid', '5.00');
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/cancel?')));
        $order->refresh();
        $this->assertSame('processing', $order->status);
        $this->assertSame('attention', $order->carrier_stage);
        $this->assertNull($s->fresh()->active_order_id);
    }

    public function test_other_manager_or_revoked_user_cannot_create_cancel_or_refresh(): void
    {
        [$order,$actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        try {
            $w->create($s, $other, true);
            $this->fail('Wrong owner');
        } catch (AuthorizationException) {
        }
        Http::assertSentCount(1);
        $this->assertNull($s->fresh()->claim_id);
        $actor->update(['is_active' => false]);
        $this->expectException(HttpException::class);
        $w->refresh($s, $actor);
    }

    public function test_stale_status_cannot_regress_delivery_or_order_stage(): void
    {
        [$order,$actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'pickuped', 'provider_updated_at' => now(), 'version' => 2]);
        Http::fake(['*' => Http::response(array_replace($this->info('accepted'), ['updated_ts' => now()->subMinute()->toIso8601String(), 'version' => 1]))]);
        $w->refresh($s, $actor, true);
        $this->assertSame('pickuped', $s->fresh()->status);
        $this->assertSame(2, $s->version);
        $this->assertSame('processing', $order->fresh()->status);
    }

    public function test_scheduler_only_reads_existing_due_claims_and_never_creates_or_accepts_them(): void
    {
        [$order,$actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $this->artisan('yandex:sync-shipments')->assertSuccessful();
        Http::assertSentCount(1);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'estimating', 'next_check_at' => now()->subMinute()]);
        Http::fake(['*' => Http::response($this->info('ready_for_approval'))]);
        $this->artisan('yandex:sync-shipments')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/claims/info?'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/create') || str_contains($r->url(), '/accept'));
        $this->assertSame('ready_for_approval', $s->fresh()->status);
    }

    public function test_crm_form_and_actions_work_with_fake_provider_and_customers_cannot_open_them(): void
    {
        [$order,$actor] = $this->order();
        $this->fakeQuotes();
        $this->actingAs($actor);
        Livewire::test(CreateYandexShipment::class)->fillForm($this->input($order) + ['order_id' => $order->id])->call('create')->assertHasNoFormErrors();
        $s = YandexShipment::sole();
        Livewire::test(ViewYandexShipment::class, ['record' => $s->id])->assertSee('Создать заявку без вызова курьера')->assertSee('12,36');
        $this->actingAs(User::factory()->create())->get(YandexShipmentResource::getUrl('view', ['record' => $s]))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_edit_uses_version_and_requires_a_new_offer_before_confirmation(): void
    {
        [$order,$actor] = $this->order();
        $version = 1;
        $stage = 'ready_for_approval';
        Http::fake(function ($r) use (&$version, &$stage) {
            if (str_contains($r->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            if (str_contains($r->url(), '/create?')) {
                return Http::response(['id' => self::CLAIM, 'version' => 1, 'status' => 'estimating']);
            }
            if (str_contains($r->url(), '/edit?')) {
                $version++;
                $stage = 'estimating';

                return Http::response(['id' => self::CLAIM, 'version' => $version, 'status' => $stage]);
            }

            return Http::response(array_replace($this->info($stage), ['version' => $version]));
        });
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        $s = $w->amend($s, array_replace($this->input($order), ['destination' => 'Минск, другой адрес, 10']), $actor);
        $this->assertSame(2, $s->version);
        $this->assertSame('estimating', $s->status);
        $this->assertNull($s->price);
        $this->assertSame('Минск, другой адрес, 10', $s->payload['route_points'][1]['address']['fullname']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/edit?claim_id='.self::CLAIM.'&version=1') && ! isset($r['auto_accept']));
        $this->assertSame('processing', $order->fresh()->status);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/accept'));
    }

    public function test_uncertain_edit_blocks_courier_call_until_changes_are_confirmed(): void
    {
        [$order,$actor] = $this->order();
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            if (str_contains($r->url(), '/create?')) {
                return Http::response(['id' => self::CLAIM, 'version' => 1, 'status' => 'estimating']);
            }
            if (str_contains($r->url(), '/edit?')) {
                throw new ConnectionException('timeout');
            }

            return Http::response($this->info('ready_for_approval'));
        });
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        try {
            $w->amend($s, array_replace($this->input($order), ['destination' => 'Минск, новый адрес, 20']), $actor);
            $this->fail('Timeout expected');
        } catch (YandexDeliveryException) {
        }
        $this->assertNotNull($s->fresh()->pending_payload);
        try {
            $w->accept($s, $actor, 1, '12.36');
            $this->fail('Cannot confirm uncertain changes');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/accept'));
    }

    public function test_tracking_driver_and_handover_code_use_the_existing_claim_without_new_shipments(): void
    {
        [$order,$actor] = $this->order();
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            if (str_contains($r->url(), '/create?')) {
                return Http::response(['id' => self::CLAIM, 'version' => 1, 'status' => 'estimating']);
            }
            if (str_contains($r->url(), 'tracking-links')) {
                return Http::response(['route_points' => [['type' => 'destination', 'sharing_link' => 'https://delivery.yandex.by/route/test']]]);
            }
            if (str_contains($r->url(), 'confirmation_code')) {
                return Http::response(['code' => '1234', 'attempts' => 3]);
            }
            if (str_contains($r->url(), 'driver-voiceforwarding')) {
                return Http::response(['phone' => '+375291111111', 'ext' => '123', 'ttl_seconds' => 300]);
            }

            return Http::response($this->info('ready_for_pickup_confirmation'));
        });
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        $this->assertSame('https://delivery.yandex.by/route/test', $w->tracking($s, $actor));
        $this->assertSame('1234', $w->confirmation($s, $actor)['code']);
        $this->assertSame('+375291111111', $w->driver($s, $actor)['phone']);
        $this->assertSame('processing', $order->fresh()->status);
        $this->assertFalse($w->safeLink('javascript:alert(1)'));
        $this->assertFalse($w->safeLink('https://yandex.ru.attacker.test/track'));
        Livewire::actingAs($actor)->test(ViewYandexShipment::class, ['record' => $s->id])->mountAction('confirmationCode')->assertSee('1234');
    }

    public function test_onec_closure_does_not_claim_customer_received_a_yandex_order(): void
    {
        [$order,$actor] = $this->order();
        $this->fakeQuotes();
        $s = app(YandexShipmentWorkflow::class)->quote($order, $this->input($order), $actor);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'accepted']);
        $order->forceFill(['delivery_type' => 'yandex', 'onec_order_guid' => '11111111-1111-1111-1111-111111111111', 'onec_posted' => true, 'onec_doc_status' => 'Закрыт', 'carrier_stage' => 'created'])->saveQuietly();
        $stages = app(OneCOrderStages::class);
        $this->assertNull($stages->target($order));
        $order->forceFill(['carrier_stage' => 'transit'])->saveQuietly();
        $this->assertSame('shipped', $stages->target($order));
        $order->forceFill(['carrier_stage' => 'delivered'])->saveQuietly();
        $this->assertSame('delivered', $stages->target($order));
    }

    public function test_schedule_packages_and_office_contacts_are_sent_without_collecting_money(): void
    {
        [$order, $actor] = $this->order();
        $input = $this->input($order);
        $input['pickup_point'] = 'office';
        $input['tariff'] = 'cargo';
        $input['cargo_type'] = 'lcv_m';
        $input['cargo_loaders'] = 1;
        $input['pickup_at'] = now()->addDay()->utc()->format('Y-m-d H:i:s');
        $input['packages'][0]['quantity'] = 2;
        $input['packages'][0]['weight'] = 25;
        $input['packages'][] = $input['packages'][0];
        $body = app(YandexShipmentPayload::class)->build($order, $input);
        $this->assertSame('+375293512982', $body['route_points'][0]['contact']['phone']);
        $this->assertSame([27.694377, 53.831659], $body['route_points'][0]['address']['coordinates']);
        $this->assertSame('lcv_m', $body['client_requirements']['cargo_type']);
        $this->assertSame(1, $body['client_requirements']['cargo_loaders']);
        $this->assertSame(2, $body['items'][0]['quantity']);
        $this->assertSame(2, count($body['items']));
        $this->assertSame(0.2, $body['items'][0]['size']['length']);
        $this->assertSame(Carbon::parse($input['pickup_at'], 'UTC')->timestamp, Carbon::parse($body['due'])->timestamp);
        $this->assertFalse($body['auto_accept']);
        $this->assertStringNotContainsString('payment_on_delivery', json_encode($body));
        $this->assertStringNotContainsString('buyout', json_encode($body));
        Http::assertNothingSent();
    }

    public function test_creation_requires_explicit_goods_ready_confirmation(): void
    {
        [$order, $actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        try {
            $w->create($s, $actor);
            $this->fail('Goods readiness must be confirmed');
        } catch (ValidationException) {
        }
        Http::assertSentCount(1);
        $this->assertNull($s->fresh()->claim_id);
    }

    public function test_existing_yandex_claim_blocks_other_carriers_until_confirmed_cancelled(): void
    {
        [$order, $actor] = $this->order();
        $this->fakeQuotes();
        $s = app(YandexShipmentWorkflow::class)->quote($order, $this->input($order), $actor);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'estimating']);
        $this->assertStringContainsString('Яндекс', app(EvropochtaOrderShipment::class)->unavailableReason($order));
        try {
            app(VamExpressOrderDelivery::class)->select($order, $actor);
            $this->fail('Cannot select a second carrier');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Яндекс', $e->validator->errors()->first());
        }
        Http::assertSentCount(1);
    }

    public function test_after_pickup_cancellation_requires_support_without_cancel_api_call(): void
    {
        [$order, $actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'pickuped']);
        Http::fake([self::API.'claims/info*' => Http::response($this->info('pickuped'))]);
        $this->assertSame('unavailable', $w->cancellation($s, $actor)['state']);
        try {
            $w->cancel($s, $actor, 'free', '0.00');
            $this->fail('Cannot cancel after handover');
        } catch (ValidationException) {
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/claims/cancel'));
    }

    public function test_cancelled_vam_shipment_allows_yandex_but_cannot_overwrite_its_progress(): void
    {
        [$order, $actor] = $this->order();
        $vam = VamExpressShipment::create(['remote_id' => str_repeat('b', 32), 'display_id' => 'TEST-VAM', 'city' => 'Минск', 'cargo' => 'Test', 'carrier_status' => 'Отменена']);
        $vam->forceFill(['order_id' => $order->id])->save();
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'check-price')) {
                return Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']]);
            }
            if (str_contains($r->url(), '/create?')) {
                return Http::response(['id' => self::CLAIM, 'version' => 1, 'status' => 'estimating']);
            }

            return Http::response($this->info('pickuped'));
        });
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s = $w->create($s, $actor, true);
        $w->refresh($s, $actor, true);
        $vam->update(['carrier_status' => 'Обработана']);
        app(CarrierOrderProgress::class)->vam($vam, now());
        $order->refresh();
        $this->assertSame('yandex', $order->carrier_provider);
        $this->assertSame('transit', $order->carrier_stage);
        $this->assertSame('shipped', $order->status);
    }

    public function test_tariff_help_updates_for_the_selected_cargo_size_and_counts_all_parcels(): void
    {
        [$order, $actor] = $this->order();
        $input = $this->input($order);
        $input['tariff'] = 'cargo';
        $input['cargo_type'] = 'lcv_m';
        $input['packages'][0]['quantity'] = 3;
        $input['packages'][0]['weight'] = 12;
        Livewire::actingAs($actor)->test(CreateYandexShipment::class)->fillForm($input)
            ->assertSee('Курьер может быть пешим')->assertSee('5,07')->assertSee('36,00')
            ->assertSee('700 кг')->assertSee('Грузовой');
        Http::assertNothingSent();
    }

    public function test_oversized_or_overweight_total_is_rejected_before_any_provider_request(): void
    {
        [$order, $actor] = $this->order();
        $base = $this->input($order);
        $cases = [];
        $overweight = $base;
        $overweight['packages'][0]['weight'] = 8;
        $overweight['packages'][0]['quantity'] = 3;
        $cases[] = $overweight;
        $oversized = $base;
        $oversized['tariff'] = 'cargo';
        $oversized['packages'][0]['width'] = 97;
        $cases[] = $oversized;
        $tooMuchVolume = $base;
        $tooMuchVolume['packages'][0] = ['title' => 'Parcels', 'quantity' => 2, 'weight' => 1, 'length' => 100, 'width' => 60, 'height' => 50, 'cost_value' => 1];
        $cases[] = $tooMuchVolume;
        foreach ($cases as $input) {
            try {
                app(YandexShipmentWorkflow::class)->quote($order, $input, $actor);
                $this->fail('Invalid cargo must be rejected before the API');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('packages', $error->errors());
            }
        }
        $this->assertSame(0, YandexShipment::count());
        Http::assertNothingSent();
    }

    public function test_yandex_fit_warning_blocks_courier_even_if_status_is_ready_for_approval(): void
    {
        [$order, $actor] = $this->order();
        $this->fakeQuotes();
        $w = app(YandexShipmentWorkflow::class);
        $s = $w->quote($order, $this->input($order), $actor);
        $s->update(['claim_id' => self::CLAIM, 'status' => 'estimating']);
        Http::fake([self::API.'claims/info*' => Http::response(array_replace($this->info('ready_for_approval'), ['warnings' => [['code' => 'not_fit_in_car']]]))]);
        try {
            $w->accept($s, $actor, 1, '12.36');
            $this->fail('Cannot dispatch cargo that does not fit');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('не помещается', $error->validator->errors()->first());
        }
        $this->assertTrue($s->fresh()->details['not_fit_in_car']);
        Livewire::actingAs($actor)->test(ViewYandexShipment::class, ['record' => $s->id])->assertSee('Груз не помещается')->assertActionDisabled('acceptClaim');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/claims/accept'));
    }

    private function order(): array
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($actor);
        $order = Order::create(['number' => 'TEST-YA-'.Str::random(8), 'status' => 'processing', 'customer_name' => 'Test customer', 'customer_phone' => '+375291234567', 'customer_email' => 'example@example.test', 'delivery_type' => 'courier', 'payment_type' => 'card', 'payment_status' => 'paid', 'subtotal' => 75, 'total' => 75, 'manager_id' => $actor->id, 'delivery_city' => 'Минск', 'delivery_address' => 'Селицкого, 39Б']);
        $order->items()->create(['product_name' => 'Test product', 'quantity' => 1, 'price' => 75, 'total' => 75]);

        return [$order, $actor];
    }

    private function input(Order $order): array
    {
        return array_replace(app(YandexShipmentPayload::class)->defaults($order), ['packages' => [['title' => 'Test parcel', 'quantity' => 1, 'weight' => 1, 'length' => 20, 'width' => 20, 'height' => 20, 'cost_value' => 75]]]);
    }

    private function info(string $status, string $price = '12.36'): array
    {
        return ['id' => self::CLAIM, 'status' => $status, 'version' => 1, 'updated_ts' => now()->toIso8601String(), 'pricing' => ['offer' => ['price' => $price, 'valid_until' => now()->addMinutes(10)->toIso8601String()], 'currency' => 'BYN'], 'route_points' => [['id' => 100, 'type' => 'source'], ['id' => 200, 'type' => 'destination']]];
    }

    private function fakeQuotes(): void
    {
        Http::fake([self::API.'check-price' => Http::response(['price' => '12.36', 'currency_rules' => ['code' => 'BYN']])]);
    }
}

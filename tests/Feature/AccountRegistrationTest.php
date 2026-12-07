<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\B2bAccessRequestNotifier;
use App\Services\NewRegistrationTelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class AccountRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_legal_entity_registration_creates_pending_b2b_application(): void
    {
        Http::fake([
            'grp.nalog.gov.by/*' => Http::response([
                'row' => [
                    'vunp' => '190123456',
                    'vnaimp' => 'Общество с ограниченной ответственностью «Теплосервис»',
                    'vnaimk' => 'ООО «Теплосервис»',
                    'vpadres' => 'г. Минск, ул. Тепловая, 10',
                    'vkods' => 'Действующий',
                ],
            ]),
        ]);
        $notifier = $this->mock(B2bAccessRequestNotifier::class);
        $notifier->shouldReceive('notify')->once()->withArgs(
            fn (User $user): bool => $user->email === 'office@teplo.by',
        );
        $registrationNotifier = $this->mock(NewRegistrationTelegramNotifier::class);
        $registrationNotifier->shouldReceive('send')->once()->withArgs(
            fn (User $user): bool => $user->email === 'office@teplo.by' && $user->hasVerifiedEmail(),
        )->andReturnTrue();

        $landing = $this->get('/partners?utm_source=partner-campaign')->assertOk();
        $this->withCookie('partner_attribution', $landing->getCookie('partner_attribution')->getValue());
        $response = $this->post(route('register'), [
            '_form' => 'register',
            'account_type' => 'legal',
            'company_name' => 'ООО «Теплосервис»',
            'company_inn' => '190123456',
            'name' => 'Иван Петров',
            'phone' => '+375291112233',
            'email' => 'office@teplo.by',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'privacy_accepted' => '1',
        ]);

        $response->assertRedirect(route('verification.notice'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'office@teplo.by',
            'phone' => '+375291112233',
            'client_type' => 'wholesale',
            'b2b_approved' => false,
            'company_name' => 'ООО «Теплосервис»',
        ]);
        $this->assertDatabaseHas('b2b_clients', [
            'status' => 'pending',
            'company_name' => 'ООО «Теплосервис»',
            'unp' => '190123456',
            'contact_email' => 'office@teplo.by',
            'utm_source' => 'partner-campaign',
        ]);
        $this->assertDatabaseHas('crm_counterparties', [
            'unp' => '190123456',
            'legal_name' => 'Общество с ограниченной ответственностью «Теплосервис»',
            'legal_address' => 'г. Минск, ул. Тепловая, 10',
        ]);
        $user = User::query()->where('email', 'office@teplo.by')->firstOrFail();
        $this->assertNotNull($user->b2bClient?->counterparty_id);
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmailNotification::class);

        $verificationUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->get($verificationUrl)->assertRedirect(route('account'));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_registration_company_lookup_returns_official_company_data(): void
    {
        Http::fake([
            'grp.nalog.gov.by/*' => Http::response([
                'row' => [
                    'vunp' => '191355768',
                    'vnaimp' => 'Общество с ограниченной ответственностью «СанБизнесГруп»',
                    'vnaimk' => 'ООО «СанБизнесГруп»',
                    'vpadres' => 'г. Минск, ул. Селицкого, д. 39Б',
                    'vkods' => 'Действующий',
                ],
            ]),
        ]);

        $this->postJson(route('registration.company-lookup'), ['unp' => '191355768'])
            ->assertOk()
            ->assertJsonPath('data.short_name', 'ООО «СанБизнесГруп»')
            ->assertJsonPath('data.address', 'г. Минск, ул. Селицкого, д. 39Б');
    }

    public function test_individual_registration_creates_retail_account_without_b2b_application(): void
    {
        $notifier = $this->mock(B2bAccessRequestNotifier::class);
        $notifier->shouldNotReceive('notify');

        $this->post(route('register'), [
            '_form' => 'register',
            'account_type' => 'retail',
            'name' => 'Анна Иванова',
            'phone' => '+375292223344',
            'email' => 'anna@example.by',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'privacy_accepted' => '1',
        ])->assertRedirect(route('verification.notice'));

        $user = User::query()->where('email', 'anna@example.by')->firstOrFail();
        $this->assertSame('retail', $user->client_type->value);
        $this->assertFalse($user->b2b_approved);
        $this->assertDatabaseMissing('b2b_clients', ['user_id' => $user->id]);
        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_unverified_user_is_kept_out_of_account_until_email_is_confirmed(): void
    {
        $user = User::factory()->unverified()->create([
            'email' => 'pending@example.by',
        ]);

        $this->post(route('login.submit'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('verification.notice'));

        $this->get(route('account'))->assertRedirect(route('verification.notice'));
    }

    public function test_email_verification_notification_uses_kotlov_brand_template(): void
    {
        $user = User::factory()->unverified()->create([
            'name' => 'Иван Петров',
            'email' => 'brand@example.by',
        ]);

        $message = (new VerifyEmailNotification)->toMail($user);
        $html = (string) $message->render();

        $this->assertSame('Подтвердите email — KOTLOV.BY', $message->subject);
        $this->assertStringContainsString('АКТИВАЦИЯ АККАУНТА', $html);
        $this->assertStringContainsString('Активировать аккаунт', $html);
        $this->assertStringContainsString('Иван Петров', $html);
        $this->assertStringContainsString('KOTLOV.BY', $html);
    }

    public function test_registration_requires_explicit_privacy_consent(): void
    {
        $this->post(route('register'), [
            '_form' => 'register',
            'account_type' => 'retail',
            'name' => 'Анна Иванова',
            'phone' => '+375292223344',
            'email' => 'privacy@example.by',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
        ])->assertSessionHasErrors('privacy_accepted');

        $this->assertDatabaseMissing('users', ['email' => 'privacy@example.by']);
    }

    public function test_registration_forms_show_legal_and_individual_account_types(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSeeText('Юридическое лицо')
            ->assertSeeText('Физическое лицо')
            ->assertSeeText('Компания / ИП')
            ->assertSeeText('Введите 9 цифр УНП — название и адрес заполнятся автоматически.')
            ->assertSeeText('обработки персональных данных');
    }

    public function test_missing_sms_code_keeps_the_registration_tab_open_with_the_error(): void
    {
        config(['services.sms_by.enabled' => true]);

        $this->from(route('login'))->post(route('register'), ['_form' => 'register'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['phone_verification_token', 'phone_code']);

        $this->withCookie(config('session.cookie'), session()->getId())->get(route('login'))->assertOk()
            ->assertSee('id="tab-register" class="login-tab-content active"', false)
            ->assertSeeText('Сначала запросите код подтверждения телефона.');
    }

    public function test_registration_modal_reopens_after_a_server_validation_error(): void
    {
        config(['services.sms_by.enabled' => true]);

        $this->from('/')->post(route('register'), ['_form' => 'modal-register'])
            ->assertRedirect('/')
            ->assertSessionHasErrors('phone_code');

        $this->withCookie(config('session.cookie'), session()->getId())->get('/')->assertOk()
            ->assertSeeText('Введите код из SMS.')
            ->assertSee("bootstrap.Modal.getOrCreateInstance(document.getElementById('register')).show()", false);
    }

    public function test_sms_code_verifies_phone_during_registration(): void
    {
        config()->set('services.sms_by', [
            'enabled' => true,
            'base_url' => 'https://app.sms.by',
            'token' => 'test-token',
            'password_object_id' => '123',
            'alphaname_id' => '456',
            'message' => 'Код подтверждения на Kotlov.by: %CODE%',
            'timeout' => 10,
            'verification_ttl' => 300,
        ]);

        Http::fake([
            'app.sms.by/*' => Http::response([
                'status' => 'ok',
                'parts' => 1,
                'len' => 39,
                'sms_id' => 2208471,
                'code' => '123456',
            ]),
        ]);

        $send = $this->postJson(route('registration.phone.send-code'), [
            'phone' => '+375 (29) 222-33-44',
        ]);

        $send->assertOk()
            ->assertJsonPath('message', 'Код отправлен на указанный номер.')
            ->assertJsonStructure(['verification_token', 'expires_in']);

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_starts_with($request->url(), 'https://app.sms.by/api/v1/sendSmsMessageWithCode')
                && ($query['token'] ?? null) === 'test-token'
                && ($query['phone'] ?? null) === '375292223344'
                && ($query['password_object_id'] ?? null) === '123';
        });

        $notifier = $this->mock(B2bAccessRequestNotifier::class);
        $notifier->shouldNotReceive('notify');

        $order = Order::create([
            'number' => 'KOT-CLAIM-1',
            'status' => 'new',
            'customer_name' => 'Анна Иванова',
            'customer_phone' => '+375292223344',
            'delivery_type' => 'pickup',
            'payment_type' => 'cash',
            'subtotal' => 200,
            'total' => 200,
        ]);

        $this->withSession(['claimable_order_number' => $order->number])->post(route('register'), [
            '_form' => 'register',
            'account_type' => 'retail',
            'name' => 'Анна Иванова',
            'phone' => '+375 (29) 222-33-44',
            'email' => 'verified@example.by',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'privacy_accepted' => '1',
            'phone_verification_token' => $send->json('verification_token'),
            'phone_code' => '123456',
        ])->assertRedirect(route('verification.notice'));

        $user = User::query()->where('email', 'verified@example.by')->firstOrFail();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertSame($user->id, $order->fresh()->user_id);
    }

    public function test_registration_rejects_an_incorrect_sms_code(): void
    {
        config()->set('services.sms_by', [
            'enabled' => true,
            'base_url' => 'https://app.sms.by',
            'token' => 'test-token',
            'password_object_id' => '123',
            'alphaname_id' => '456',
            'message' => 'Код: %CODE%',
            'timeout' => 10,
            'verification_ttl' => 300,
        ]);

        Http::fake([
            'app.sms.by/*' => Http::response([
                'status' => 'ok',
                'sms_id' => 2208472,
                'code' => '654321',
            ]),
        ]);

        $send = $this->postJson(route('registration.phone.send-code'), [
            'phone' => '+375291112244',
        ])->assertOk();

        $this->post(route('register'), [
            '_form' => 'register',
            'account_type' => 'retail',
            'name' => 'Тестовый клиент',
            'phone' => '+375291112244',
            'email' => 'wrong-code@example.by',
            'password' => 'secret1234',
            'password_confirmation' => 'secret1234',
            'privacy_accepted' => '1',
            'phone_verification_token' => $send->json('verification_token'),
            'phone_code' => '111111',
        ])->assertSessionHasErrors('phone_code');

        $this->assertDatabaseMissing('users', ['email' => 'wrong-code@example.by']);
    }
}

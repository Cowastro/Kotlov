<?php

namespace Tests\Feature;

use App\Models\InstallerApplication;
use App\Models\InstallerProfile;
use App\Models\User;
use App\Services\InstallerApplicationConverter;
use App\Services\SmsByClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class InstallerPhoneLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_existing_installer_without_email_can_sign_in_and_complete_the_profile(): void
    {
        $profile = $this->installer();
        $user = $profile->user;
        $this->expectCode();

        $this->get(route('login'))->assertSee('Вход монтажника по SMS');
        $this->post(route('b2b.installer-phone.send'), ['phone' => '8 (029) 123-45-67'])
            ->assertRedirect(route('b2b.installer-phone'));
        $this->from(route('b2b.installer-phone'))->post(route('b2b.installer-phone.confirm'), ['phone_code' => '111111'])
            ->assertSessionHasErrors('phone_code');
        $this->assertGuest();
        $this->post(route('b2b.installer-phone.confirm'), ['phone_code' => '123456'])
            ->assertRedirect(route('b2b.cabinet', ['section' => 'page']));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertNull($user->fresh()->email_verified_at);
        $this->get(route('b2b.cabinet', ['section' => 'page']))
            ->assertOk()->assertSee('Моя страница монтажника')->assertSee('E-mail для входа');

        $this->from(route('b2b.cabinet', ['section' => 'page']))->put(route('account.installer-profile.update'), [
            'contact_name' => 'Монтажник', 'phone' => $user->phone, 'bio' => 'Устанавливаю системы отопления.',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Устанавливаю системы отопления.', $profile->fresh()->bio);
        $this->assertFalse($profile->fresh()->is_published);
    }

    public function test_phone_login_requires_eligibility_and_the_browser_that_requested_the_code(): void
    {
        $profile = $this->installer();
        $user = $profile->user;
        $this->expectCode();

        $this->from(route('b2b.installer-phone'))->post(route('b2b.installer-phone.confirm'), ['phone_code' => '123456'])
            ->assertSessionHasErrors('phone_code');
        $this->post(route('b2b.installer-phone.send'), ['phone' => $user->phone])->assertRedirect();

        $user->b2bClient()->update(['status' => 'paused']);
        $this->from(route('b2b.installer-phone'))->post(route('b2b.installer-phone.confirm'), ['phone_code' => '123456'])
            ->assertSessionHasErrors('phone_code');
        $this->assertGuest();
    }

    public function test_an_ambiguous_installer_number_cannot_receive_a_login_code(): void
    {
        $profile = $this->installer();
        User::factory()->create(['phone' => '375291234567', 'role' => 'installer']);
        $this->mock(SmsByClient::class)->shouldNotReceive('sendVerificationCode');

        $this->post(route('b2b.installer-phone.send'), ['phone' => $profile->user->phone])->assertRedirect();
        $this->from(route('b2b.installer-phone'))->post(route('b2b.installer-phone.confirm'), ['phone_code' => '123456'])
            ->assertSessionHasErrors('phone_code');
        $this->assertGuest();
    }

    public function test_email_is_linked_to_the_same_account_only_after_confirming_the_message(): void
    {
        $profile = $this->installer();
        $user = $profile->user;
        $this->expectCode();
        config(['mail.mailers.transactional' => ['transport' => 'array']]);
        Mail::purge('transactional');

        $this->post(route('b2b.installer-phone.send'), ['phone' => $user->phone])->assertRedirect();
        $this->post(route('b2b.installer-phone.confirm'), ['phone_code' => '123456'])->assertRedirect();
        $this->post(route('b2b.installer-email.send'), ['email' => 'Real.Installer@example.test'])->assertSessionHasNoErrors();

        $transport = Mail::mailer('transactional')->getSymfonyTransport();
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame('real.installer@example.test', $message->getTo()[0]->getAddress());
        $this->assertSame($user->email, $user->fresh()->email);

        preg_match('~https?://\S+~', $message->getTextBody(), $link);
        $this->get(URL::temporarySignedRoute('b2b.installer-email.confirm', now()->addMinute(), ['token' => 'invalid']))
            ->assertForbidden();
        $this->get($link[0])->assertRedirect(route('b2b.cabinet', ['section' => 'page']));
        $this->assertSame('real.installer@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame($user->id, $profile->fresh()->user_id);
        $this->assertSame('real.installer@example.test', $user->b2bClient()->firstOrFail()->contact_email);
        $this->get($link[0])->assertForbidden();
    }

    private function installer(): InstallerProfile
    {
        $application = InstallerApplication::query()->create([
            'status' => 'new', 'contact_name' => 'Монтажник', 'phone' => '+375 (29) 123-45-67',
            'city' => 'Минск',
        ]);

        return app(InstallerApplicationConverter::class)->convert($application, false);
    }

    private function expectCode(): void
    {
        config(['services.sms_by.enabled' => true]);
        $this->mock(SmsByClient::class)->shouldReceive('sendVerificationCode')->once()
            ->with('375291234567')->andReturn(['code' => '123456', 'sms_id' => 'login-test-sms']);
    }
}

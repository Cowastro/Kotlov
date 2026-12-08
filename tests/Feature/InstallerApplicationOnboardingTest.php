<?php

namespace Tests\Feature;

use App\Filament\Resources\InstallerApplications\Pages\ViewInstallerApplication;
use App\Filament\Resources\InstallerProfiles\InstallerProfileResource;
use App\Mail\InstallerB2bInvitationMail;
use App\Models\InstallerApplication;
use App\Models\User;
use App\Services\InstallerApplicationConverter;
use App\Services\SmsByClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InstallerApplicationOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_accepting_from_the_application_opens_a_draft_and_sends_mail_and_sms(): void
    {
        Mail::fake();
        $this->mock(SmsByClient::class, function ($mock): void {
            $mock->shouldReceive('configuredForSms')->andReturn(true);
            $mock->shouldReceive('sendSms')->once()->withArgs(
                fn ($phone, $sender, $message) => $phone === '375291234567'
                    && str_ends_with($message, "\nhttps://kotlov.by/b2b/cabinet")
                    && mb_strlen($message) <= 70,
            )->andReturn('sms-123');
        });
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $application = $this->application();

        $this->actingAs($admin);
        $screen = Livewire::test(ViewInstallerApplication::class, ['record' => $application->id])
            ->assertSee('Принять')->callAction('approved')->assertHasNoActionErrors();
        $application->refresh();
        $profile = $application->installerProfile;
        $this->assertSame('approved', $application->status);
        $this->assertSame('sms-123', $application->approval_sms_id);
        $this->assertFalse($profile->is_published);
        $this->assertSame('Гродно', $profile->city);
        $this->assertNull($profile->bio);
        $screen->assertRedirect(InstallerProfileResource::getUrl('edit', ['record' => $profile]));

        $mail = Mail::sent(InstallerB2bInvitationMail::class)->sole();
        $this->assertTrue($mail->hasTo($application->email));
        $this->assertStringContainsString('Моя страница монтажника', $mail->render());
        auth()->logout();
        $this->post($mail->activationUrl, ['password' => 'test-password-123', 'password_confirmation' => 'test-password-123'])
            ->assertRedirect(route('b2b.cabinet', ['section' => 'page']));
        $this->get(route('b2b.cabinet', ['section' => 'page']))->assertOk()->assertSee('Моя страница монтажника');
    }

    public function test_approval_does_not_change_a_staff_account_with_a_matching_email(): void
    {
        $application = $this->application();
        $staff = User::factory()->create(['email' => $application->email, 'role' => 'admin', 'is_active' => true]);

        try {
            app(InstallerApplicationConverter::class)->convert($application, false);
            $this->fail('The application must be rejected for this account.');
        } catch (ValidationException) {
            $this->assertSame('admin', $staff->fresh()->role);
            $this->assertSame('new', $application->fresh()->status);
        }
    }

    public function test_missing_email_still_allows_sms_and_retry_sends_only_the_missing_invitation(): void
    {
        Mail::fake();
        $this->mock(SmsByClient::class, function ($mock): void {
            $mock->shouldReceive('configuredForSms')->andReturn(true);
            $mock->shouldReceive('sendSms')->once()->andReturn('sms-456');
        });
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $application = $this->application();
        $application->update(['email' => null]);

        Livewire::test(ViewInstallerApplication::class, ['record' => $application->id])
            ->callAction('approved')->assertHasNoActionErrors();
        Mail::assertNothingSent();
        $this->assertSame('sms-456', $application->fresh()->approval_sms_id);
        $profileId = $application->fresh()->installer_profile_id;

        $application->update(['email' => 'corrected@example.test']);
        Livewire::test(ViewInstallerApplication::class, ['record' => $application->id])
            ->callAction('approved')->assertHasNoActionErrors();
        Mail::assertSent(InstallerB2bInvitationMail::class, fn ($mail) => $mail->hasTo('corrected@example.test'));
        $this->assertSame($profileId, $application->fresh()->installer_profile_id);
    }

    private function application(): InstallerApplication
    {
        return InstallerApplication::query()->create([
            'status' => 'new', 'contact_name' => 'Тестовый монтажник', 'phone' => '+375 29 123-45-67',
            'email' => 'onboarding@example.test', 'city' => 'Гродно', 'message' => 'Личный комментарий заявки.',
            'specializations' => ['kotly'],
        ]);
    }
}

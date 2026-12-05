<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\OneCReference;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderAuthor;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OneCOrderAuthorBindingTest extends TestCase
{
    use RefreshDatabase;

    private function reference(string $key): OneCReference
    {
        return OneCReference::create(['kind' => 'user', 'ref_key' => $key,
            'description' => 'Готто Денис Геннадьевич', 'deletion_mark' => false, 'is_folder' => false]);
    }

    public function test_explicit_binding_resolves_identical_names_and_survives_renaming(): void
    {
        $first = $this->reference('eeeeeeee-0000-0000-0000-000000000001');
        $chosen = $this->reference('eeeeeeee-0000-0000-0000-000000000002');
        $actor = User::factory()->create(['name' => 'Денис Готто', 'onec_user_key' => $chosen->ref_key]);
        $service = app(OneCOrderAuthor::class);
        $this->assertSame($chosen->ref_key, $service->key($actor->fresh()));
        $actor->update(['name' => 'Денис']);
        $this->assertSame($chosen->ref_key, $service->key($actor->fresh()));
        $this->assertCount(2, $service->options());
        $this->assertNotSame($service->options()[$first->ref_key], $service->options()[$chosen->ref_key]);
    }

    public function test_unbound_duplicates_are_still_blocked_instead_of_choosing_another_author(): void
    {
        $this->reference('eeeeeeee-0000-0000-0000-000000000001');
        $this->reference('eeeeeeee-0000-0000-0000-000000000002');
        $actor = User::factory()->create(['name' => 'Денис Готто']);
        $this->expectException(DomainException::class);
        app(OneCOrderAuthor::class)->key($actor);
    }

    public function test_deleted_binding_does_not_fall_back_to_another_identically_named_user(): void
    {
        $chosen = $this->reference('eeeeeeee-0000-0000-0000-000000000001');
        $this->reference('eeeeeeee-0000-0000-0000-000000000002');
        $actor = User::factory()->create(['name' => 'Денис Готто', 'onec_user_key' => $chosen->ref_key]);
        $chosen->update(['deletion_mark' => true]);
        $this->expectException(DomainException::class);
        app(OneCOrderAuthor::class)->key($actor);
    }

    public function test_admin_can_save_the_exact_one_c_user_in_employee_card(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'manager', 'first_name' => 'Денис', 'last_name' => 'Готто']);
        $chosen = $this->reference('eeeeeeee-0000-0000-0000-000000000001');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $employee->id])
            ->fillForm(['onec_user_key' => $chosen->ref_key])->call('save')->assertHasNoFormErrors();
        $this->assertSame($chosen->ref_key, $employee->fresh()->onec_user_key);
    }

    public function test_invalid_reference_is_rejected_by_employee_form(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $employee = User::factory()->create(['role' => 'manager', 'first_name' => 'Денис', 'last_name' => 'Готто']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $employee->id])
            ->fillForm(['onec_user_key' => 'eeeeeeee-0000-0000-0000-000000000099'])->call('save')
            ->assertHasFormErrors(['onec_user_key']);
        $this->assertNull($employee->fresh()->onec_user_key);
    }

    public function test_manager_cannot_assign_binding_through_self_service_profile(): void
    {
        $employee = User::factory()->create(['role' => 'manager']);
        $chosen = $this->reference('eeeeeeee-0000-0000-0000-000000000001');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($employee)->test(EditProfile::class)
            ->set('data.onec_user_key', $chosen->ref_key)->call('save')->assertHasNoFormErrors();
        $this->assertNull($employee->fresh()->onec_user_key);
    }
}

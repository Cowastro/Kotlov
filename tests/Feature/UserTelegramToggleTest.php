<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserTelegramToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_toggle_reflects_saved_telegram_username(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $linked = User::factory()->create(['role' => 'manager', 'telegram_username' => 'nikita_test']);
        $plain = User::factory()->create(['role' => 'manager', 'telegram_username' => null]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $linked->id])
            ->assertSchemaStateSet(['configure_telegram' => true, 'telegram_username' => 'nikita_test']);
        Livewire::actingAs($admin)->test(EditUser::class, ['record' => $plain->id])
            ->assertSchemaStateSet(['configure_telegram' => false]);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\OfficeAssistant\AssistantOwnership;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class InstallOfficeAssistant extends Command
{
    protected $signature = 'crm:assistant-install';

    protected $description = 'Создать неинтерактивную учётную запись Виртуальный ассистент; пилот не включает';

    public function handle(): int
    {
        if (User::where('service_key', AssistantOwnership::SERVICE_KEY)->exists()) {
            $this->info('Служебная учётная запись уже существует.');

            return self::SUCCESS;
        }
        if (User::where('email', 'ai_order_manager@assistant.invalid')->exists()) {
            $this->error('Адрес уже занят; пользователь не изменён.');

            return self::FAILURE;
        }
        $u = new User;
        $u->forceFill(['service_key' => AssistantOwnership::SERVICE_KEY, 'name' => 'Виртуальный ассистент', 'email' => 'ai_order_manager@assistant.invalid', 'password' => Str::random(80), 'role' => 'client', 'is_active' => false, 'is_crm_user' => false, 'can_manage_b2b_orders' => false])->save();
        $this->info('Создана служебная учётная запись ID '.$u->id.'. Пилот выключен до настройки ящиков и даты старта.');

        return self::SUCCESS;
    }
}

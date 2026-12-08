<?php

namespace App\Services;

use App\Enums\ClientType;
use App\Models\InstallerApplication;
use App\Models\InstallerProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InstallerApplicationConverter
{
    private const SPECIALIZATION_MAP = [
        'kotly' => 'heating',
        'teplovye_nasosy' => 'heatpump',
        'kaminy' => 'fireplace',
        'dymohody' => 'chimney',
        'otoplenie' => 'heating',
        'radiatory' => 'radiators',
        'tverdotoplivnye_kotly' => 'solid_fuel',
        'pelletnye_kotly' => 'pellet',
        'teplye_poly' => 'underfloor',
        'bani' => 'sauna',
    ];

    public function __construct(private readonly B2bClientWorkflow $b2bClients) {}

    public function convert(InstallerApplication $application, bool $publish = true): InstallerProfile
    {
        return DB::transaction(function () use ($application, $publish) {
            $application = InstallerApplication::query()
                ->lockForUpdate()
                ->findOrFail($application->getKey());

            if ($application->installer_profile_id) {
                return InstallerProfile::query()->findOrFail($application->installer_profile_id);
            }

            $user = $this->resolveUser($application);
            $profile = $user->installerProfile;

            if (! $profile) {
                $profile = InstallerProfile::query()->create([
                    'user_id' => $user->id,
                    ...$this->profileData($application, $publish),
                ]);
            } else {
                $profile->fill($this->missingProfileData($profile, $application));
                $profile->save();
            }

            $b2bClient = $user->b2bClient;
            if ($b2bClient?->status !== 'approved') {
                $b2bClient = $this->b2bClients->registerApplication(
                    $user, array_filter($application->only(\App\Http\Middleware\CapturePartnerAttribution::FIELDS)),
                );
                $this->b2bClients->approve($b2bClient);
            }

            $application->update([
                'installer_profile_id' => $profile->id,
                'status' => 'approved',
            ]);

            return $profile->refresh();
        });
    }

    private function resolveUser(InstallerApplication $application): User
    {
        $user = null;

        if ($application->email) {
            $user = User::query()->where('email', $application->email)->first();
        }

        if (! $user && $application->phone && User::query()->where('phone', $application->phone)->exists()) {
            throw ValidationException::withMessages(['email' => 'Телефон уже есть в другом аккаунте. Проверьте e-mail для входа перед приёмом заявки.']);
        }

        if ($user && (! ($user->isClient() || $user->isInstaller()) || ! $user->is_active
            || in_array($user->b2bClient?->status, ['paused', 'rejected'], true)
            || ($user->b2bClient && $user->b2bClient->partner_type !== 'installer'))) {
            throw ValidationException::withMessages(['email' => 'Этот e-mail связан с аккаунтом другого типа или с ограниченным доступом. Проверьте данные заявки.']);
        }

        $email = $application->email
            ?: "installer.application.{$application->id}@profiles.kotlov.by";

        if (! $user) {
            $user = User::query()->create([
                'name' => $application->contact_name,
                'email' => $email,
                'password' => Str::random(40),
                'role' => 'installer',
                'client_type' => ClientType::Installer,
                'phone' => $application->phone,
                'is_active' => true,
                'b2b_approved' => true,
                'company_name' => $application->company_name,
                'b2b_comment' => "Создан из заявки монтажника #{$application->id}",
            ]);
        } else {
            $user->update([
                'role' => 'installer',
                'client_type' => ClientType::Installer,
                'phone' => $user->phone ?: $application->phone,
                'is_active' => true,
                'b2b_approved' => true,
                'company_name' => $user->company_name ?: $application->company_name,
            ]);
        }

        return $user;
    }

    private function profileData(InstallerApplication $application, bool $publish): array
    {
        $specializations = $this->mapSpecializations($application->specializations ?? []);
        $experience = (int) ($application->experience_years ?? 0);

        return [
            'contact_name' => $application->contact_name,
            'phone' => $application->phone,
            'email' => $application->email,
            'company_name' => $application->company_name,
            'experience_years' => $experience,
            'city' => $application->city,
            'region' => $application->city === 'Минск' ? 'Минск' : null,
            'work_regions' => $application->city === 'Минск' ? ['Минск'] : null,
            'work_cities' => $application->city ? [$application->city] : null,
            'slug' => $this->uniqueSlug($application),
            'short_description' => $experience > 0
                ? "Монтажник инженерных систем, опыт {$experience} лет"
                : 'Монтажник инженерных систем',
            'specializations' => $specializations,
            'status' => $publish ? 'active' : 'pending',
            'is_published' => $publish,
            'is_verified' => false,
            'priority_until' => $publish && $this->hasLaunchPrioritySlot() ? now()->addDays(90) : null,
        ];
    }

    private function missingProfileData(InstallerProfile $profile, InstallerApplication $application): array
    {
        $source = $this->profileData($application, false);
        $data = [];

        foreach ($source as $field => $value) {
            if (in_array($field, ['status', 'is_published', 'is_verified', 'priority_until'], true)) {
                continue;
            }

            if (blank($profile->{$field}) && filled($value)) {
                $data[$field] = $value;
            }
        }

        return $data;
    }

    private function hasLaunchPrioritySlot(): bool
    {
        return InstallerProfile::query()
            ->where('priority_until', '>', now())
            ->count() < 30;
    }

    private function mapSpecializations(array $specializations): array
    {
        return collect($specializations)
            ->map(fn (string $specialization) => self::SPECIALIZATION_MAP[$specialization] ?? $specialization)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function uniqueSlug(InstallerApplication $application): string
    {
        $base = Str::slug($application->company_name ?: $application->contact_name)
            ?: "montazhnik-{$application->id}";
        $slug = $base;
        $suffix = 2;

        while (InstallerProfile::query()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}

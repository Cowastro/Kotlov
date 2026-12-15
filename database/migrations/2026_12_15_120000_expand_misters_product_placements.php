<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NOTE = 'МИСТЕРС: расширение 15.12.2026. Состав и стоимость монтажа по согласованию; подключение газа и первый пуск не заявлены.';

    public function up(): void
    {
        $profile = DB::table('installer_profiles')->where('slug', 'up-misters')->first();
        if (! $profile) {
            return;
        }

        DB::transaction(function () use ($profile) {
            // Keep the existing per-city admin controls, placement IDs and their request history.
            $cities = DB::table('cities')->where('is_active', true)->where('slug', '!=', 'lida')->pluck('id');
            $categories = DB::table('categories')->where('is_active', true)->whereIn('slug', [
                'kotly', 'pechki', 'topki', 'elektrokamini', 'pechi-dlya-bani',
                'radiatory', 'teplyj-pol', 'teplovyie-nasosyi', 'dymohody', 'pelletnye-gorelki',
            ])->pluck('id');
            $existing = DB::table('installer_placements')->where('installer_profile_id', $profile->id)->get()
                ->mapWithKeys(fn ($row) => [$row->city_id.':'.$row->category_id => true]);
            $rows = [];
            foreach ($cities as $cityId) {
                foreach ($categories as $categoryId) {
                    if ($existing->has($cityId.':'.$categoryId)) {
                        continue; // Do not reactivate a place a manager has switched off.
                    }
                    $rows[] = ['installer_profile_id' => $profile->id, 'city_id' => $cityId, 'category_id' => $categoryId,
                        'is_active' => true, 'is_advertisement' => false, 'sort' => 0, 'note' => self::NOTE,
                        'created_at' => now(), 'updated_at' => now()];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('installer_placements')->insert($chunk);
            }
            DB::table('installer_placements')->where('installer_profile_id', $profile->id)
                ->whereIn('city_id', DB::table('cities')->where('slug', 'lida')->select('id'))
                ->update(['is_active' => false, 'updated_at' => now()]);

            $skills = array_values(array_unique(array_merge(json_decode($profile->specializations ?: '[]', true) ?: [], [
                'heating', 'heatpump', 'radiators', 'solid_fuel', 'pellet', 'underfloor', 'fireplace', 'chimney', 'sauna',
            ])));
            DB::table('installer_profiles')->where('id', $profile->id)->update([
                'nationwide' => true,
                'specializations' => json_encode($skills, JSON_UNESCAPED_UNICODE),
                'short_description' => 'Монтаж печей, каминов, котлов и систем отопления. Выезд по Беларуси; состав работ и стоимость — по согласованию.',
                'updated_at' => now(),
            ]);
            // No invitations or lead dispatch: notification preferences and existing requests stay untouched.
        });
    }

    public function down(): void
    {
        DB::table('installer_placements')->where('note', self::NOTE)->update(['is_active' => false, 'updated_at' => now()]);
        // Do not overwrite subsequent edits to the installer's profile or the original pilot placement.
    }
};

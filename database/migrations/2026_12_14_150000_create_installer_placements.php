<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installers shown on product cards: who, in which city, for which category (with its subcategories),
 * when, and whether the place is paid («Реклама»). Events count impressions of the installer list,
 * profile clicks and requests per placement. Selling placements is not part of this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installer_placements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installer_profile_id')->constrained('installer_profiles')->cascadeOnDelete();
            $table->foreignId('city_id')->constrained('cities')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_advertisement')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['city_id', 'category_id', 'is_active'], 'installer_placements_lookup');
        });

        Schema::create('installer_placement_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installer_placement_id')->constrained('installer_placements')->cascadeOnDelete();
            $table->string('event', 20);
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('install_request_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['installer_placement_id', 'event', 'created_at'], 'installer_placement_events_lookup');
        });

        Schema::table('install_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('installer_placement_id')->nullable()->after('installer_profile_id');
            $table->index('installer_placement_id');
        });

        $this->seedMinskGasBoilerPilot();
    }

    /** Pilot: УП «МИСТЕРС» for gas boilers in Minsk — data, not template code; it is switched off in the admin. */
    private function seedMinskGasBoilerPilot(): void
    {
        $profileId = DB::table('installer_profiles')
            ->where('email', 'minskstroy2026@gmail.com')
            ->where('is_published', true)
            ->where('status', 'active')
            ->value('id');
        $cityId = DB::table('cities')->where('slug', 'minsk')->value('id');
        $categoryId = DB::table('categories')->where('slug', 'gazovye')->value('id');
        if (! $profileId || ! $cityId || ! $categoryId) {
            return;
        }

        DB::table('installer_placements')->insert([
            'installer_profile_id' => $profileId,
            'city_id' => $cityId,
            'category_id' => $categoryId,
            'is_active' => true,
            'is_advertisement' => false,
            'sort' => 0,
            'note' => 'Пилот: монтаж котельных. Подключение газа и первый пуск не заявлены.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::table('install_requests', function (Blueprint $table) {
            $table->dropIndex(['installer_placement_id']);
            $table->dropColumn('installer_placement_id');
        });
        Schema::dropIfExists('installer_placement_events');
        Schema::dropIfExists('installer_placements');
    }
};

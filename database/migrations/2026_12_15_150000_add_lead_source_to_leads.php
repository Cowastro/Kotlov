<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['contact_requests', 'install_requests', 'orders'];

    private const FIELDS = ['utm_source', 'utm_medium', 'utm_campaign', 'ref', 'referrer_host'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name): void {
                foreach (['utm_source', 'utm_medium', 'utm_campaign', 'ref'] as $field) {
                    if (! Schema::hasColumn($name, $field)) {
                        $table->string($field, 80)->nullable();
                    }
                }
                if (! Schema::hasColumn($name, 'referrer_host')) {
                    $table->string('referrer_host', 120)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(self::FIELDS));
        }
    }
};

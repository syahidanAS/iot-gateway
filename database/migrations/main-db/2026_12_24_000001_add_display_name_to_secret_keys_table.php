<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('secret_keys', 'display_name')) {
            Schema::table('secret_keys', function (Blueprint $table) {
                $table->string('display_name', 80)->nullable()->after('device_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('secret_keys', 'display_name')) {
            Schema::table('secret_keys', function (Blueprint $table) {
                $table->dropColumn('display_name');
            });
        }
    }
};

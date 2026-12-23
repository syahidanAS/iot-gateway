<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'is_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_admin')->default(false)->index()->after('password');
            });
        }

        // Promote the earliest account to admin if no admin exists yet so the
        // primary owner immediately has access to the Admin CMS after migrating.
        $hasAdmin = DB::table('users')->where('is_admin', true)->exists();
        if (!$hasAdmin) {
            $firstId = DB::table('users')->orderBy('id')->value('id');
            if ($firstId !== null) {
                DB::table('users')->where('id', $firstId)->update(['is_admin' => true]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_admin');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('device_shares', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('device_id')->index();
            $table->unsignedBigInteger('owner_id')->index();
            $table->unsignedBigInteger('invited_user_id')->nullable()->index();
            $table->string('invited_email')->nullable()->index();
            $table->string('role', 20)->default('controller'); // controller | viewer
            $table->string('status', 20)->default('pending'); // pending | accepted | declined | revoked
            $table->string('invite_code', 16)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();

            $table->index(['invited_user_id', 'status']);
            $table->index(['invited_email', 'status']);
            $table->index(['owner_id', 'device_id']);
            $table->unique(['device_id', 'invited_email']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('device_shares');
    }
};

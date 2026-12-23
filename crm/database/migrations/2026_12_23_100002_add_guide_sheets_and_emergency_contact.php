<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lives only in the CRM: the plugin doesn't ask for it, and its sync never writes these columns.
        Schema::table('registration_participants', function (Blueprint $table) {
            $table->string('emergency_name', 120)->nullable();
            $table->string('emergency_phone', 40)->nullable();
        });

        Schema::table('check_ins', function (Blueprint $table) {
            // Who marked the arrival from the guide's sheet, where there is no CRM user.
            $table->string('guide_name', 120)->nullable();
        });

        Schema::create('guide_sheets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('evr_activity_id')->unique();
            $table->string('token', 64)->unique();
            $table->string('guide_name', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('last_opened_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guide_sheets');
        Schema::table('check_ins', fn (Blueprint $table) => $table->dropColumn('guide_name'));
        Schema::table('registration_participants', fn (Blueprint $table) => $table->dropColumn(['emergency_name', 'emergency_phone']));
    }
};

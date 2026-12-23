<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('evr_activity_id')->index();
            $table->string('activity_name', 200);
            $table->text('message');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name', 150)->nullable();
            $table->timestamps();
        });

        Schema::create('trip_notice_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_notice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('registration_participant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('full_name', 250);
            $table->string('channel', 10);
            $table->string('address', 190);
            $table->string('status', 10)->default('pending');
            $table->string('provider_id', 190)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['trip_notice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_notice_deliveries');
        Schema::dropIfExists('trip_notices');
    }
};

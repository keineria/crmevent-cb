<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            // The address does not exist or refuses mail for good; broadcasts skip it until it is corrected.
            $table->timestamp('bounced_at')->nullable()->index();
            $table->string('bounce_reason', 300)->nullable();
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->timestamp('bounced_at')->nullable();
            $table->string('bounce_type', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['bounced_at']);
            $table->dropColumn(['bounced_at', 'bounce_reason']);
        });
        Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn(['bounced_at', 'bounce_type']));
    }
};

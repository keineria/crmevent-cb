<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data behind the campaign audiences (what each person spent per fair and the service they buy most), saved audiences,
 * and how each campaign is sent: hours allowed for advertising, dates tied to the fair and campaigns that stay open.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_editions', function (Blueprint $table) {
            // COP paid for that person's own registration that year. Null = the CRM doesn't know; 0 = courtesy.
            $table->decimal('spent', 12, 2)->nullable()->after('details');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->string('favorite_product', 20)->nullable()->index()->after('preferred_products_manual');
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->boolean('business_hours')->default(true)->after('scheduled_at');
            $table->json('schedule_anchor')->nullable()->after('business_hours');
            $table->date('continuous_until')->nullable()->after('schedule_anchor');
            $table->timestamp('audience_checked_at')->nullable()->after('continuous_until');
        });

        Schema::create('campaign_audiences', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->json('segment');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_audiences');
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn(['business_hours', 'schedule_anchor', 'continuous_until', 'audience_checked_at']));
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['favorite_product']);
            $table->dropColumn('favorite_product');
        });
        Schema::table('contact_editions', fn (Blueprint $table) => $table->dropColumn('spent'));
    }
};

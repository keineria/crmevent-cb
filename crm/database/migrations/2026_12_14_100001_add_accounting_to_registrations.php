<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad: where each purchase was paid (from EVR CRM Bridge 1.3) and the invoice follow-up kept only in the
 * CRM. Only adds nullable columns: the orders already mirrored keep every value they have, and get the payment
 * data on the next hourly check or with "Traer datos de pago".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            // From WooCommerce, through the bridge.
            $table->string('payment_method', 80)->nullable()->index();
            $table->string('payment_method_title', 150)->nullable();
            $table->string('transaction_id', 150)->nullable();
            $table->json('payment_details')->nullable();
            $table->decimal('refunded_total', 14, 2)->nullable();
            $table->timestamp('payment_synced_at')->nullable();

            // Kept only in the CRM.
            $table->json('invoice_data')->nullable();
            $table->timestamp('invoice_sent_at')->nullable()->index();
            $table->foreignId('invoice_sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('invoice_number', 60)->nullable();
            $table->string('invoice_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoice_sent_by');
            $table->dropIndex(['payment_method']);
            $table->dropIndex(['invoice_sent_at']);
            $table->dropColumn([
                'payment_method', 'payment_method_title', 'transaction_id', 'payment_details', 'refunded_total', 'payment_synced_at',
                'invoice_data', 'invoice_sent_at', 'invoice_number', 'invoice_note',
            ]);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - checkouts keep the price agreed when the client started paying: the order is created
 *   from it, even if the freelancer edits the package/proposal meanwhile;
 * - orders remember their status before a cancel request, to go back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateway_checkouts', function (Blueprint $table) {
            $table->decimal('base_price', 12, 2)->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status_before_cancel', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_checkouts', fn (Blueprint $table) => $table->dropColumn('base_price'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('status_before_cancel'));
    }
};

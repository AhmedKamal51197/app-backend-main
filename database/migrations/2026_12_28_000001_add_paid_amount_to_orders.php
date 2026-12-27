<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the client really paid (price + commission + gateway fee): refunded in full when the
 * freelancer rejects the order. Null on older orders, see Order::paidAmount().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->decimal('paid_amount', 12, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('paid_amount'));
    }
};

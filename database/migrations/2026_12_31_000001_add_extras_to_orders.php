<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The extras bought with a service: [{id, title, price, days}], as they were when the client paid.
 */
return new class extends Migration
{
    private const TABLES = ['payment_gateway_checkouts', 'orders'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'extras')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('extras')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('extras'));
        }
    }
};

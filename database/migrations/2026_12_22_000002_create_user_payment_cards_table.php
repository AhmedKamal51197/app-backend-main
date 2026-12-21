<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cards saved at Tap. The card itself (number, CVV) stays at Tap; we only keep
 * Tap's ids and what is needed to show the card (brand, last four, expiry).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'tap_customer_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('tap_customer_id', 64)->nullable()->index();
            });
        }

        if (!Schema::hasTable('user_payment_cards')) {
            Schema::create('user_payment_cards', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('tap_customer_id', 64);
                $table->string('tap_card_id', 64)->unique();
                $table->string('payment_agreement_id', 80)->nullable();
                $table->string('brand', 30)->nullable();
                $table->string('first_six', 6)->nullable();
                $table->string('last_four', 4)->nullable();
                $table->unsignedTinyInteger('exp_month')->nullable();
                $table->unsignedSmallInteger('exp_year')->nullable();
                $table->string('fingerprint', 100)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_payment_cards');

        if (Schema::hasColumn('users', 'tap_customer_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['tap_customer_id']);
                $table->dropColumn('tap_customer_id');
            });
        }
    }
};

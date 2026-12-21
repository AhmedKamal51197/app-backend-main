<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // In-app notifications: event type, routing data and a per-recipient
        // event key so the same event can never be stored twice.
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('type', 64)->nullable()->after('reference_id');
            $table->json('data')->nullable()->after('type');
            $table->string('event_key', 191)->nullable()->after('data');
            $table->unique(['user_id', 'event_key']);
        });

        // reference was a fixed enum (service/system/chat/order); new events need
        // project, proposal, wallet, withdrawal, kyc and support as well.
        DB::statement("ALTER TABLE notifications MODIFY reference VARCHAR(30) NOT NULL DEFAULT 'system'");

        Schema::table('users', function (Blueprint $table) {
            $table->string('locale', 5)->default('ar')->after('fcm_token');
        });

        Schema::create('user_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 255)->unique();
            $table->string('platform', 20)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('notification_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('type', 64);
            $table->string('event_key', 191);
            $table->string('channel', 10); // database | push | mail
            $table->string('target', 255)->default('');
            $table->string('status', 10); // pending | sent | failed | skipped
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['event_key', 'user_id', 'channel', 'target'], 'notification_deliveries_unique');
            $table->index(['status', 'channel']);
        });

        foreach (['projects', 'services'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->timestamp('rejected_at')->nullable();
                $table->text('rejection_reason')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['projects', 'services'] as $tableName) {
            if (Schema::hasColumn($tableName, 'rejected_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn(['rejected_at', 'rejection_reason']);
                });
            }
        }

        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('user_devices');

        if (Schema::hasColumn('users', 'locale')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('locale');
            });
        }

        if (Schema::hasColumn('notifications', 'event_key')) {
            // MySQL reuses the (user_id, event_key) unique index for the user_id foreign
            // key, so give the key its own index back before dropping the unique one.
            $hasOwnIndex = collect(DB::select("SHOW INDEX FROM notifications WHERE Key_name = 'notifications_user_id_foreign'"))->isNotEmpty();
            if (!$hasOwnIndex) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->index('user_id', 'notifications_user_id_foreign');
                });
            }
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'event_key']);
                $table->dropColumn(['type', 'data', 'event_key']);
            });
        }

        DB::table('notifications')->whereNotIn('reference', ['service', 'system', 'chat', 'order'])->update(['reference' => 'system']);
        DB::statement("ALTER TABLE notifications MODIFY reference ENUM('service','system','chat','order') NOT NULL DEFAULT 'system'");
    }
};

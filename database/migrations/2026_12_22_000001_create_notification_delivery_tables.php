<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Every step checks what already exists, so the migration can be re-run safely
     * after a partial failure (MySQL does not roll back schema changes).
     */
    public function up(): void
    {
        // In-app notifications: event type, routing data and a per-recipient
        // event key so the same event can never be stored twice.
        foreach ([['type', 'reference_id'], ['data', 'type'], ['event_key', 'data']] as [$column, $after]) {
            if (!Schema::hasColumn('notifications', $column)) {
                Schema::table('notifications', function (Blueprint $table) use ($column, $after) {
                    match ($column) {
                        'type' => $table->string('type', 64)->nullable()->after($after),
                        'data' => $table->json('data')->nullable()->after($after),
                        'event_key' => $table->string('event_key', 191)->nullable()->after($after),
                    };
                });
            }
        }
        if (!$this->hasIndex('notifications', 'notifications_user_id_event_key_unique')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->unique(['user_id', 'event_key']);
            });
        }

        // reference was a fixed enum (service/system/chat/order); new events need
        // project, proposal, wallet, withdrawal, kyc and support as well.
        DB::statement("ALTER TABLE notifications MODIFY reference VARCHAR(30) NOT NULL DEFAULT 'system'");

        if (!Schema::hasColumn('users', 'locale')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('locale', 5)->default('ar');
            });
        }

        if (!Schema::hasTable('user_devices')) {
            Schema::create('user_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('token', 255)->unique();
                $table->string('platform', 20)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('notification_deliveries')) {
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
        }

        foreach (['projects', 'services'] as $tableName) {
            if (!Schema::hasColumn($tableName, 'rejected_at')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->timestamp('rejected_at')->nullable();
                });
            }
            if (!Schema::hasColumn($tableName, 'rejection_reason')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->text('rejection_reason')->nullable();
                });
            }
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(DB::select("SHOW INDEX FROM `$table` WHERE Key_name = ?", [$name]))->isNotEmpty();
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

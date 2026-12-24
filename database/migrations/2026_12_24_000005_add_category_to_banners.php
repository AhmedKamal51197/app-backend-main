<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A category page banner belongs to its category (before: matched only by a key
 * built from the English title, so new / renamed categories had no banner).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('banners', 'category_id')) {
            Schema::table('banners', function (Blueprint $table) {
                $table->unsignedBigInteger('category_id')->nullable()->after('type')->index();
            });
        }

        // link the existing "category_<slug>" banners
        foreach (DB::table('categories')->get(['id', 'title_en']) as $category) {
            if (!$category->title_en) {
                continue;
            }
            DB::table('banners')
                ->whereNull('category_id')
                ->where('key', 'category_' . Str::slug($category->title_en))
                ->update(['category_id' => $category->id]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('banners', 'category_id')) {
            Schema::table('banners', function (Blueprint $table) {
                $table->dropIndex(['category_id']);
                $table->dropColumn('category_id');
            });
        }
    }
};

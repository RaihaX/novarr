<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Home's "Create your first category" card, per account:
 *   home_category_prompt_off_at — hidden (Account → Home, or an app); null =
 *                                 shown while the reader has no category.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'home_category_prompt_off_at')) {
            Schema::table('users', fn(Blueprint $t) => $t->timestamp('home_category_prompt_off_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'home_category_prompt_off_at')) {
            Schema::table('users', fn(Blueprint $t) => $t->dropColumn('home_category_prompt_off_at'));
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The organiser's league ID from the import (M10): a clue for finding the shop,
 * not its identity. Not unique: one shop can appear under two league IDs
 * (docs/pokedata.md, Shop; decisions.md, 26 Nov).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('league_id')->nullable()->index()->after('city');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('league_id');
        });
    }
};

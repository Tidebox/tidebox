<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The colour palette of the app chosen by the owner (App\Support\Palette):
     * the preset name or "custom", the seed colour and the generated tokens
     * of the light and dark theme. Null is the built-in palette. Additive.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('palette')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('palette');
        });
    }
};

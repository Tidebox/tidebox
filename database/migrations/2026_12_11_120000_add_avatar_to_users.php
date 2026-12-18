<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The owner's avatar (App\Services\Avatars): an icon and a colour (two
     * nullable names, null being the initial on the primary colour), or a
     * picture. The picture is a small square WebP kept in its own table, so
     * it is in the database dump with everything else and is not read with
     * every request that loads the user. Additive.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_icon', 48)->nullable();
            $table->string('avatar_color', 16)->nullable();
            // Set while the picture is the avatar; also its version in URLs.
            $table->timestamp('avatar_image_at')->nullable();
        });

        Schema::create('user_avatars', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('mime', 32);
            // Base64 of the bytes: plain text binds the same way on every driver.
            $table->text('image');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_avatars');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['avatar_icon', 'avatar_color', 'avatar_image_at']);
        });
    }
};

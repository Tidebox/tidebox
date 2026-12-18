<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * WebDAV locks (DAV class 2), read and written by sabre's PDO lock
     * backend through App\Dav\LockBackend. The column names and types are
     * the ones that backend queries; they are not Laravel conventions.
     *
     *  - uri: the locked path, "u<user id>/<path inside the user's tree>"
     *    (see LockBackend), so two accounts never share a lock;
     *  - created + timeout: unix time the lock was taken or refreshed and
     *    its lifetime in seconds (always 1800: the backend fixes 30 min);
     *  - scope: 1 shared, 2 exclusive; depth: 0 or -1 (infinity).
     *
     * Expired rows are ignored by every query and removed daily by
     * cloudspace:prune-dav.
     */
    public function up(): void
    {
        Schema::create('dav_locks', function (Blueprint $table) {
            $table->id();
            $table->text('owner')->nullable();
            $table->unsignedInteger('timeout')->nullable();
            $table->unsignedInteger('created')->nullable();
            $table->string('token', 100)->index();
            $table->smallInteger('scope')->nullable();
            $table->smallInteger('depth')->nullable();
            $table->text('uri');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dav_locks');
    }
};

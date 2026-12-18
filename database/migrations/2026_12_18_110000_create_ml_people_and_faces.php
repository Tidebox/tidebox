<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People (ML task "faces", docs/ml.md): the faces found in the owner's
 * photos and the people they are grouped into.
 *
 * ml_faces: one row per face, with its box in the picture the service
 * received, the detector's score, a sharpness measure, the 128-number
 * SFace vector (float32, base64, L2-normalised) and a small square WebP of
 * the face (base64), so the People pages need no image work. Deleted with
 * the file. person_id is null for faces not (yet) grouped; manual marks a
 * face the owner placed by hand, which grouping never moves again.
 *
 * ml_people: a person is a group of faces. name null: not named yet.
 * vector_sum is the sum of the vectors of its faces (float32, base64):
 * its direction is the person's "average face", kept across "analyse
 * again" for named people so their new faces find them. Counts and the
 * cover are worked out from ml_faces when a page needs them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ml_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120)->nullable();
            $table->boolean('hidden')->default(false);
            // A face chosen by the owner as the picture of the person;
            // no foreign key (the two tables point at each other).
            $table->unsignedBigInteger('cover_face_id')->nullable();
            $table->text('vector_sum')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'hidden']);
        });

        Schema::create('ml_faces', function (Blueprint $table) {
            $table->id();
            $table->uuid('file_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('ml_people')->nullOnDelete();
            $table->boolean('manual')->default(false);
            // Box in the pixels of the picture analysed (picture_w x picture_h).
            $table->unsignedInteger('box_x');
            $table->unsignedInteger('box_y');
            $table->unsignedInteger('box_w');
            $table->unsignedInteger('box_h');
            $table->unsignedInteger('picture_w');
            $table->unsignedInteger('picture_h');
            $table->float('score');
            $table->float('sharpness');
            $table->string('model', 128);
            $table->text('vector');
            $table->text('crop')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->foreign('file_id')->references('id')->on('files')->cascadeOnDelete();
            $table->index('file_id');
            $table->index(['user_id', 'person_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ml_faces');
        Schema::dropIfExists('ml_people');
    }
};

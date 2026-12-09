<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uploaded files (product photo, supplier invoice photo or scan, prescription photo). The bytes live on the
 * private "local" disk under uploads/<store>/<kind>/ with random names (never under the web root) and are
 * served only through a signed link; the backup archive carries the whole uploads folder (D-078).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('kind', 30); // product_photo | purchase_invoice | prescription_photo
            $table->string('owner_type', 60);
            $table->unsignedBigInteger('owner_id');
            $table->string('path', 200); // relative to the local disk
            $table->string('thumb_path', 200)->nullable(); // images only
            $table->string('mime', 60);
            $table->unsignedInteger('size_bytes');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('original_name', 120)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['owner_type', 'owner_id']);
            $table->index(['store_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};

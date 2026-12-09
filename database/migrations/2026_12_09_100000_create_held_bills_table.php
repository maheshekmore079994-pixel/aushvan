<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A bill put on hold at the counter (customer went to fetch money, a second customer in a hurry). Only the cart
 * is kept — product, unit, quantity, batch, discount, price — never a price or stock reservation: resuming
 * prices the cart again like a fresh one (BUSINESS_WORKFLOWS "Hold / resume bill").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('label', 60);
            $table->text('lines'); // JSON list of cart lines
            $table->timestamps();
            $table->index(['store_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_bills');
    }
};

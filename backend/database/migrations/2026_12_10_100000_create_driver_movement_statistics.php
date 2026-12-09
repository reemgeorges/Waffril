<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            $table->uuid('movement_epoch')->nullable();
            $table->dateTime('movement_epoch_at', 3)->nullable();
        });
        Schema::create('driver_movement_states', function (Blueprint $table) {
            $table->foreignId('driver_id')->primary()->constrained('drivers')->cascadeOnDelete();
            $table->uuid('epoch')->nullable();
            $table->uuid('sample_id');
            $table->string('source_token_id', 64)->nullable();
            $table->dateTime('observed_at', 3);
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->decimal('accuracy_m', 8, 2);
            $table->boolean('usable');
            $table->json('orders');
        });
        Schema::create('driver_daily_distances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->date('business_date');
            $table->unsignedBigInteger('total_m')->default(0);
            $table->unsignedBigInteger('on_order_m')->default(0);
            $table->unsignedBigInteger('idle_m')->default(0);
            $table->unsignedBigInteger('transition_m')->default(0);
            $table->unsignedBigInteger('observed_seconds')->default(0);
            $table->unsignedInteger('segments')->default(0);
            $table->unsignedInteger('gaps')->default(0);
            $table->unique(['driver_id', 'business_date'], 'uq_driver_daily_distance');
        });
        Schema::create('driver_order_distances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_id')->constrained('drivers')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->date('business_date');
            $table->unsignedBigInteger('to_pickup_m')->default(0);
            $table->unsignedBigInteger('to_customer_m')->default(0);
            $table->unsignedBigInteger('shared_m')->default(0);
            $table->unsignedInteger('segments')->default(0);
            $table->unique(['driver_id', 'order_id', 'business_date'], 'uq_driver_order_distance');
            $table->index(['driver_id', 'business_date']);
            $table->index(['order_id', 'driver_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_order_distances');
        Schema::dropIfExists('driver_daily_distances');
        Schema::dropIfExists('driver_movement_states');
        Schema::table('drivers', fn (Blueprint $table) => $table->dropColumn(['movement_epoch', 'movement_epoch_at']));
    }
};

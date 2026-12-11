<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_cash_settlements', function (Blueprint $table) {
            $table->decimal('written_off_amount', 18, 4)->default(0);
        });
        Schema::create('driver_cash_settlement_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('driver_cash_settlement_id')->constrained('driver_cash_settlements', 'id', 'fk_dcsr_settlement')->cascadeOnDelete();
            $table->foreignId('admin_id')->constrained('admins', 'id', 'fk_dcsr_admin')->restrictOnDelete();
            $table->uuid('operation_id');
            $table->string('kind', 16);
            $table->decimal('amount', 18, 4);
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at');
            $table->unique(['driver_cash_settlement_id', 'operation_id'], 'uq_dcsr_operation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driver_cash_settlement_receipts');
        Schema::table('driver_cash_settlements', fn (Blueprint $table) => $table->dropColumn('written_off_amount'));
    }
};

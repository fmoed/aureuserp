<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignId('product_id')
                ->constrained('asset_products')
                ->restrictOnDelete();

            $table->foreignId('warehouse_id')
                ->nullable()
                ->constrained('asset_warehouses')
                ->restrictOnDelete();

            $table->string('asset_tag');
            $table->string('serial_no')->nullable();
            $table->string('secondary_serial_no')->nullable();
            $table->string('status')->default('available')->index();
            $table->string('condition')->default('new')->index();
            $table->string('accounting_treatment')->default('capitalized')->index();

            $table->decimal('initial_quantity', 15, 4)->default(1);
            $table->decimal('available_quantity', 15, 4)->default(1);

            $table->date('purchase_date')->nullable();
            $table->date('warranty_until')->nullable();
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->decimal('cost', 15, 4)->nullable();
            $table->text('note')->nullable();

            $table->foreignId('creator_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'asset_tag']);
            $table->unique(['company_id', 'serial_no']);
            $table->unique(['company_id', 'secondary_serial_no']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'condition']);
            $table->index(['company_id', 'accounting_treatment']);
            $table->index(['company_id', 'product_id', 'status']);
            $table->index(['company_id', 'warehouse_id', 'status']);
            $table->index(['company_id', 'status', 'deleted_at', 'asset_tag']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assets');
    }
};

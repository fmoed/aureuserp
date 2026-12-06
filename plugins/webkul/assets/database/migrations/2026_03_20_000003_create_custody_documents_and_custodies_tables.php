<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_documents', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->string('number');
            $table->string('type')->index();
            $table->string('status')->default('draft')->index();
            $table->string('write_off_reason')->nullable();
            $table->string('source')->default('manual');

            $table->foreignId('from_warehouse_id')
                ->nullable()
                ->constrained('asset_warehouses')
                ->restrictOnDelete();

            $table->foreignId('from_employee_id')
                ->nullable()
                ->constrained('employees_employees')
                ->restrictOnDelete();

            $table->foreignId('from_site_id')
                ->nullable()
                ->constrained('asset_sites')
                ->restrictOnDelete();

            $table->foreignId('to_warehouse_id')
                ->nullable()
                ->constrained('asset_warehouses')
                ->restrictOnDelete();

            $table->foreignId('to_employee_id')
                ->nullable()
                ->constrained('employees_employees')
                ->restrictOnDelete();

            $table->foreignId('to_site_id')
                ->nullable()
                ->constrained('asset_sites')
                ->restrictOnDelete();

            $table->timestamp('occurred_at')->index();
            $table->date('expected_return_at')->nullable();

            $table->foreignId('confirmed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('confirmed_at')->nullable();

            $table->foreignId('creator_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('note')->nullable();
            $table->json('attachments')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'occurred_at']);
            $table->index(['company_id', 'type', 'status']);
            $table->index(['company_id', 'to_employee_id']);
            $table->index(['company_id', 'from_employee_id']);
        });

        Schema::create('asset_custodies', function (Blueprint $table) {
            $table->id();

            $table->foreignId('company_id')
                ->constrained('companies')
                ->restrictOnDelete();

            $table->foreignId('asset_id')
                ->constrained('assets')
                ->restrictOnDelete();

            $table->foreignId('product_id')
                ->constrained('asset_products')
                ->restrictOnDelete();

            $table->foreignId('employee_id')
                ->nullable()
                ->constrained('employees_employees')
                ->restrictOnDelete();

            $table->foreignId('site_id')
                ->nullable()
                ->constrained('asset_sites')
                ->restrictOnDelete();

            $table->unsignedBigInteger('employee_key')->default(0);
            $table->unsignedBigInteger('site_key')->default(0);

            $table->string('condition')->default('new')->index();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->timestamp('issued_at')->index();
            $table->date('expected_return_at')->nullable()->index();

            $table->foreignId('last_document_id')
                ->nullable()
                ->constrained('custody_documents')
                ->nullOnDelete();

            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'issued_at']);
            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'site_id']);
            $table->index(['asset_id', 'employee_id', 'site_id']);
            $table->index(['company_id', 'product_id', 'employee_id']);
            $table->unique(
                ['company_id', 'asset_id', 'employee_key', 'site_key', 'condition'],
                'asset_custodies_unique_slice',
            );
        });

        Schema::create('custody_document_lines', function (Blueprint $table) {
            $table->id();

            $table->foreignId('custody_document_id')
                ->constrained('custody_documents')
                ->cascadeOnDelete();

            $table->foreignId('asset_id')
                ->constrained('assets')
                ->restrictOnDelete();

            $table->foreignId('product_id')
                ->constrained('asset_products')
                ->restrictOnDelete();

            $table->foreignId('custody_id')
                ->nullable()
                ->constrained('asset_custodies')
                ->nullOnDelete();

            $table->foreignId('from_site_id')
                ->nullable()
                ->constrained('asset_sites')
                ->restrictOnDelete();

            $table->decimal('quantity', 15, 4)->default(1);
            $table->string('condition_before')->nullable();
            $table->string('condition_after')->nullable();
            $table->decimal('unit_cost', 15, 4)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['custody_document_id', 'asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_document_lines');
        Schema::dropIfExists('asset_custodies');
        Schema::dropIfExists('custody_documents');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateInventoryTables extends Migration
{
    public function up()
    {
        Schema::create('inventory_warehouses', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('name');
            $table->string('code', 40);
            $table->string('location')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'is_default']);
        });

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('warehouse_id');
            $table->string('batch_number', 100)->nullable();
            $table->date('received_at');
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity_received', 15, 3);
            $table->decimal('quantity_on_hand', 15, 3);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->string('supplier_name')->nullable();
            $table->string('reference')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'item_id', 'warehouse_id']);
            $table->index(['company_id', 'expiry_date']);
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
            $table->foreign('warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('warehouse_id');
            $table->unsignedInteger('batch_id')->nullable();
            $table->string('type', 32);
            $table->string('direction', 3);
            $table->decimal('quantity', 15, 3);
            $table->string('reference_type', 40)->nullable();
            $table->unsignedInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('reverses_movement_id')->nullable()->unique();
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
            $table->foreign('warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
            $table->foreign('batch_id')->references('id')->on('inventory_batches')->onDelete('set null');
            $table->foreign('reverses_movement_id')->references('id')->on('inventory_movements')->onDelete('set null');
        });

        Schema::table('items', function (Blueprint $table) {
            $table->boolean('track_stock')->default(false);
            $table->decimal('reorder_level', 15, 3)->default(0);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('stock_issued_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('stock_issued_at');
        });

        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['track_stock', 'reorder_level']);
        });

        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_batches');
        Schema::dropIfExists('inventory_warehouses');
    }
}

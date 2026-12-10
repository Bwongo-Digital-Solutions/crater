<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateInventoryWorkflows extends Migration
{
    public function up()
    {
        Schema::create('inventory_suppliers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('name');
            $table->string('code', 60)->nullable();
            $table->string('contact_person')->nullable();
            $table->string('phone', 60)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'is_active']);
        });

        Schema::table('items', function (Blueprint $table) {
            $table->decimal('max_stock_level', 15, 3)->default(0);
            $table->decimal('safety_stock', 15, 3)->default(0);
            $table->unsignedSmallInteger('lead_time_days')->default(0);
            $table->string('barcode', 100)->nullable();
        });

        Schema::create('inventory_purchase_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('supplier_id');
            $table->string('order_number', 60);
            $table->date('ordered_at');
            $table->date('expected_at')->nullable();
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'order_number']);
            $table->index(['company_id', 'status']);
            $table->foreign('supplier_id')->references('id')->on('inventory_suppliers')->onDelete('restrict');
        });

        Schema::create('inventory_purchase_order_lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('purchase_order_id');
            $table->unsignedInteger('item_id');
            $table->decimal('quantity_ordered', 15, 3);
            $table->decimal('quantity_received', 15, 3)->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->timestamps();
            $table->foreign('purchase_order_id')->references('id')->on('inventory_purchase_orders')->onDelete('cascade');
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
        });

        Schema::create('inventory_goods_receipts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('purchase_order_id')->nullable();
            $table->unsignedInteger('warehouse_id');
            $table->string('receipt_number', 60);
            $table->string('delivery_note_number', 100)->nullable();
            $table->string('invoice_number', 100)->nullable();
            $table->string('supplier_name')->nullable();
            $table->string('status', 30)->default('posted');
            $table->text('notes')->nullable();
            $table->unsignedInteger('received_by')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'receipt_number']);
            $table->index(['company_id', 'created_at']);
            $table->foreign('purchase_order_id')->references('id')->on('inventory_purchase_orders')->onDelete('set null');
            $table->foreign('warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
        });

        Schema::create('inventory_goods_receipt_lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('goods_receipt_id');
            $table->unsignedInteger('item_id');
            $table->string('batch_number', 100)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity_delivered', 15, 3)->default(0);
            $table->decimal('quantity_accepted', 15, 3)->default(0);
            $table->decimal('quantity_rejected', 15, 3)->default(0);
            $table->unsignedBigInteger('unit_cost')->default(0);
            $table->text('inspection_notes')->nullable();
            $table->timestamps();
            $table->foreign('goods_receipt_id')->references('id')->on('inventory_goods_receipts')->onDelete('cascade');
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
        });

        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('transfer_number', 60);
            $table->unsignedInteger('item_id');
            $table->unsignedInteger('from_warehouse_id');
            $table->unsignedInteger('to_warehouse_id');
            $table->decimal('quantity', 15, 3);
            $table->string('status', 30)->default('completed');
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'transfer_number']);
            $table->index(['company_id', 'created_at']);
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
            $table->foreign('from_warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
            $table->foreign('to_warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
        });

        Schema::create('inventory_requisitions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('warehouse_id');
            $table->string('department', 150);
            $table->string('request_number', 60);
            $table->string('status', 30)->default('submitted');
            $table->text('purpose')->nullable();
            $table->unsignedInteger('requested_by')->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'request_number']);
            $table->index(['company_id', 'status']);
            $table->foreign('warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
        });

        Schema::create('inventory_requisition_lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('requisition_id');
            $table->unsignedInteger('item_id');
            $table->decimal('quantity_requested', 15, 3);
            $table->decimal('quantity_issued', 15, 3)->default(0);
            $table->timestamps();
            $table->foreign('requisition_id')->references('id')->on('inventory_requisitions')->onDelete('cascade');
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
        });

        Schema::create('inventory_stocktakes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('warehouse_id');
            $table->string('stocktake_number', 60);
            $table->string('status', 30)->default('counting');
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'stocktake_number']);
            $table->index(['company_id', 'status']);
            $table->foreign('warehouse_id')->references('id')->on('inventory_warehouses')->onDelete('restrict');
        });

        Schema::create('inventory_stocktake_lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('stocktake_id');
            $table->unsignedInteger('item_id');
            $table->decimal('expected_quantity', 15, 3)->default(0);
            $table->decimal('counted_quantity', 15, 3)->nullable();
            $table->decimal('variance', 15, 3)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->foreign('stocktake_id')->references('id')->on('inventory_stocktakes')->onDelete('cascade');
            $table->foreign('item_id')->references('id')->on('items')->onDelete('restrict');
        });
    }

    public function down()
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn(['max_stock_level', 'safety_stock', 'lead_time_days', 'barcode']);
        });

        Schema::dropIfExists('inventory_stocktake_lines');
        Schema::dropIfExists('inventory_goods_receipt_lines');
        Schema::dropIfExists('inventory_goods_receipts');
        Schema::dropIfExists('inventory_stocktakes');
        Schema::dropIfExists('inventory_requisition_lines');
        Schema::dropIfExists('inventory_transfers');
        Schema::dropIfExists('inventory_requisitions');
        Schema::dropIfExists('inventory_purchase_order_lines');
        Schema::dropIfExists('inventory_purchase_orders');
        Schema::dropIfExists('inventory_suppliers');
    }
}

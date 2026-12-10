<?php

namespace Crater\Http\Controllers\V1\Admin\Inventory;

use Crater\Http\Controllers\Controller;
use Crater\Models\InventoryBatch;
use Crater\Models\InventoryMovement;
use Crater\Models\InventoryWarehouse;
use Crater\Models\Item;
use Crater\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Silber\Bouncer\BouncerFacade;

class InventoryWorkflowController extends Controller
{
    private function authorizeInventory($manage = false)
    {
        abort_unless(BouncerFacade::can($manage ? 'manage-inventory' : 'view-inventory', InventoryWarehouse::class), 403);
    }

    private function companyId(Request $request)
    {
        return (int) $request->header('company');
    }

    public function suppliers(Request $request)
    {
        $this->authorizeInventory();

        return response()->json(['data' => DB::table('inventory_suppliers')->where('company_id', $this->companyId($request))->orderBy('name')->get()]);
    }

    public function storeSupplier(Request $request)
    {
        $this->authorizeInventory(true);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:60',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:60',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string',
        ]);
        $data['company_id'] = $this->companyId($request);
        $data['is_active'] = true;
        $id = DB::table('inventory_suppliers')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);

        return response()->json(['data' => DB::table('inventory_suppliers')->find($id)], 201);
    }

    public function purchaseOrders(Request $request)
    {
        $this->authorizeInventory();
        $query = DB::table('inventory_purchase_orders as po')
            ->join('inventory_suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.company_id', $this->companyId($request))
            ->select('po.*', 's.name as supplier_name')
            ->orderByDesc('po.id');
        $orders = $request->boolean('all') ? $query->get() : $query->paginate(25);
        foreach ($orders as $order) {
            $order->lines = DB::table('inventory_purchase_order_lines as l')
                ->join('items as i', 'i.id', '=', 'l.item_id')
                ->where('l.purchase_order_id', $order->id)
                ->select('l.*', 'i.name as item_name')->get();
        }

        return $request->boolean('all') ? response()->json(['data' => $orders]) : response()->json($orders);
    }

    public function storePurchaseOrder(Request $request)
    {
        $this->authorizeInventory(true);
        $data = $request->validate([
            'supplier_id' => 'required|integer',
            'ordered_at' => 'nullable|date',
            'expected_at' => 'nullable|date',
            'notes' => 'nullable|string',
            'lines' => 'required|array|min:1',
            'lines.*.item_id' => 'required|integer',
            'lines.*.quantity_ordered' => 'required|numeric|min:0.001',
            'lines.*.unit_cost' => 'nullable|integer|min:0',
        ]);
        $companyId = $this->companyId($request);
        abort_unless(DB::table('inventory_suppliers')->where('company_id', $companyId)->where('is_active', true)->where('id', $data['supplier_id'])->exists(), 422, 'Select an active supplier.');
        foreach ($data['lines'] as $line) {
            abort_unless(Item::where('company_id', $companyId)->where('id', $line['item_id'])->where('track_stock', true)->exists(), 422, 'Every purchase order line must reference a stock-tracked item.');
        }
        $order = DB::transaction(function () use ($data, $companyId, $request) {
            $id = DB::table('inventory_purchase_orders')->insertGetId([
                'company_id' => $companyId, 'supplier_id' => $data['supplier_id'],
                'order_number' => 'PO-TMP-'.uniqid(), 'ordered_at' => $data['ordered_at'] ?? now()->toDateString(),
                'expected_at' => $data['expected_at'] ?? null, 'status' => 'draft',
                'notes' => $data['notes'] ?? null, 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $number = 'PO-'.now()->format('Ymd').'-'.str_pad($id, 5, '0', STR_PAD_LEFT);
            DB::table('inventory_purchase_orders')->where('id', $id)->update(['order_number' => $number]);
            foreach ($data['lines'] as $line) {
                DB::table('inventory_purchase_order_lines')->insert([
                    'purchase_order_id' => $id, 'item_id' => $line['item_id'],
                    'quantity_ordered' => $line['quantity_ordered'], 'quantity_received' => 0,
                    'unit_cost' => $line['unit_cost'] ?? 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $id;
        });

        return response()->json(['data' => DB::table('inventory_purchase_orders')->where('id', $order)->first()], 201);
    }

    public function approvePurchaseOrder(Request $request, $id)
    {
        $this->authorizeInventory(true);
        $order = DB::table('inventory_purchase_orders')->where('company_id', $this->companyId($request))->where('id', $id)->first();
        abort_unless($order && $order->status === 'draft', 422, 'Only draft purchase orders can be approved.');
        DB::table('inventory_purchase_orders')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function receivePurchaseOrder(Request $request, $id, InventoryService $inventory)
    {
        $this->authorizeInventory(true);
        $data = $request->validate([
            'warehouse_id' => 'required|integer',
            'delivery_note_number' => 'nullable|string|max:100',
            'invoice_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'lines' => 'required|array|min:1',
            'lines.*.line_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|min:0.001',
            'lines.*.accepted_quantity' => 'nullable|numeric|min:0',
            'lines.*.batch_number' => 'nullable|string|max:100',
            'lines.*.expiry_date' => 'nullable|date|after_or_equal:today',
        ]);
        $companyId = $this->companyId($request);
        $warehouse = InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['warehouse_id']);
        DB::transaction(function () use ($id, $data, $companyId, $warehouse, $inventory, $request) {
            $order = DB::table('inventory_purchase_orders')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($order && in_array($order->status, ['approved', 'partially_received'], true), 422, 'Purchase order must be approved before receiving.');
            $receiptId = DB::table('inventory_goods_receipts')->insertGetId([
                'company_id' => $companyId, 'purchase_order_id' => $id, 'warehouse_id' => $warehouse->id,
                'receipt_number' => 'GRN-TMP-'.uniqid(), 'delivery_note_number' => $data['delivery_note_number'] ?? null,
                'invoice_number' => $data['invoice_number'] ?? null,
                'supplier_name' => DB::table('inventory_suppliers')->where('id', $order->supplier_id)->value('name'), 'status' => 'posted',
                'notes' => $data['notes'] ?? null, 'received_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $receiptNumber = 'GRN-'.now()->format('Ymd').'-'.str_pad($receiptId, 5, '0', STR_PAD_LEFT);
            DB::table('inventory_goods_receipts')->where('id', $receiptId)->update(['receipt_number' => $receiptNumber]);
            foreach ($data['lines'] as $line) {
                $poLine = DB::table('inventory_purchase_order_lines')->where('purchase_order_id', $id)->where('id', $line['line_id'])->lockForUpdate()->first();
                abort_unless($poLine, 422, 'Purchase order line not found.');
                $outstanding = round((float) $poLine->quantity_ordered - (float) $poLine->quantity_received, 3);
                abort_unless((float) $line['quantity'] <= $outstanding, 422, 'Received quantity exceeds the outstanding order quantity.');
                $accepted = array_key_exists('accepted_quantity', $line) ? (float) $line['accepted_quantity'] : (float) $line['quantity'];
                abort_unless($accepted <= (float) $line['quantity'], 422, 'Accepted quantity cannot exceed delivered quantity.');
                $rejected = round((float) $line['quantity'] - $accepted, 3);
                $item = Item::where('company_id', $companyId)->where('id', $poLine->item_id)->firstOrFail();
                if ($accepted > 0) {
                    $inventory->receive([
                        'company_id' => $companyId, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id,
                        'quantity' => $accepted, 'unit_cost' => $poLine->unit_cost,
                        'batch_number' => $line['batch_number'] ?? null, 'expiry_date' => $line['expiry_date'] ?? null,
                        'supplier_name' => DB::table('inventory_suppliers')->where('id', $order->supplier_id)->value('name'),
                        'reference' => $receiptNumber,
                    ], $request->user()->id, 'purchase_receipt');
                }
                DB::table('inventory_goods_receipt_lines')->insert([
                    'goods_receipt_id' => $receiptId, 'item_id' => $item->id,
                    'batch_number' => $line['batch_number'] ?? null, 'expiry_date' => $line['expiry_date'] ?? null,
                    'quantity_delivered' => $line['quantity'], 'quantity_accepted' => $accepted,
                    'quantity_rejected' => $rejected, 'unit_cost' => $poLine->unit_cost,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('inventory_purchase_order_lines')->where('id', $poLine->id)->update([
                    'quantity_received' => DB::raw('quantity_received + '.(float) $line['quantity']), 'updated_at' => now(),
                ]);
            }
            $remaining = DB::table('inventory_purchase_order_lines')->where('purchase_order_id', $id)->whereRaw('quantity_received < quantity_ordered')->exists();
            DB::table('inventory_purchase_orders')->where('id', $id)->update(['status' => $remaining ? 'partially_received' : 'received', 'updated_at' => now()]);
        });

        return response()->json(['success' => true, 'message' => 'Purchase order receipt posted to stock.']);
    }

    public function receiveTransfer(Request $request, $id)
    {
        $this->authorizeInventory(true);
        $companyId = $this->companyId($request);

        DB::transaction(function () use ($id, $companyId, $request) {
            $transfer = DB::table('inventory_transfers')
                ->where('company_id', $companyId)
                ->where('id', $id)
                ->lockForUpdate()
                ->first();
            abort_unless($transfer && $transfer->status === 'dispatched', 422, 'Only dispatched transfers can be received.');

            $outbound = InventoryMovement::where('company_id', $companyId)
                ->where('reference_type', 'transfer')
                ->where('reference_id', $transfer->id)
                ->where('type', 'transfer_out')
                ->where('direction', 'OUT')
                ->get();

            abort_unless($outbound->count() > 0, 422, 'No dispatched stock movements were found for this transfer.');

            foreach ($outbound as $movement) {
                $source = InventoryBatch::where('company_id', $companyId)->findOrFail($movement->batch_id);
                $quantity = (float) $movement->quantity;
                $destination = InventoryBatch::create([
                    'company_id' => $companyId,
                    'item_id' => $transfer->item_id,
                    'warehouse_id' => $transfer->to_warehouse_id,
                    'batch_number' => $source->batch_number,
                    'received_at' => now()->toDateString(),
                    'expiry_date' => $source->expiry_date,
                    'quantity_received' => $quantity,
                    'quantity_on_hand' => $quantity,
                    'unit_cost' => $source->unit_cost,
                    'supplier_name' => $source->supplier_name,
                    'reference' => $transfer->transfer_number,
                ]);

                InventoryMovement::create([
                    'company_id' => $companyId,
                    'item_id' => $transfer->item_id,
                    'warehouse_id' => $transfer->to_warehouse_id,
                    'batch_id' => $destination->id,
                    'type' => 'transfer_in',
                    'direction' => 'IN',
                    'quantity' => $quantity,
                    'reference_type' => 'transfer',
                    'reference_id' => $transfer->id,
                    'notes' => $transfer->notes,
                    'created_by' => $request->user()->id,
                ]);
            }

            DB::table('inventory_transfers')->where('id', $transfer->id)->update([
                'status' => 'received', 'received_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['success' => true, 'message' => 'Transfer received into the destination store.']);
    }

    public function goodsReceipts(Request $request)
    {
        $this->authorizeInventory();
        $query = DB::table('inventory_goods_receipts as grn')
            ->leftJoin('inventory_purchase_orders as po', 'po.id', '=', 'grn.purchase_order_id')
            ->join('inventory_warehouses as w', 'w.id', '=', 'grn.warehouse_id')
            ->where('grn.company_id', $this->companyId($request))
            ->select('grn.*', 'po.order_number', 'w.name as warehouse_name')
            ->orderByDesc('grn.id');
        $rows = $request->boolean('all') ? $query->get() : $query->paginate(25);
        foreach ($rows as $row) {
            $row->lines = DB::table('inventory_goods_receipt_lines as l')
                ->join('items as i', 'i.id', '=', 'l.item_id')
                ->where('l.goods_receipt_id', $row->id)
                ->select('l.*', 'i.name as item_name')->get();
        }

        return $request->boolean('all') ? response()->json(['data' => $rows]) : response()->json($rows);
    }

    public function returnStock(Request $request, InventoryService $inventory)
    {
        $this->authorizeInventory(true);
        $data = $request->validate([
            'item_id' => 'required|integer', 'warehouse_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.001', 'batch_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date', 'unit_cost' => 'nullable|integer|min:0',
            'source' => 'required|string|in:department,supplier', 'reason' => 'required|string|max:255',
        ]);
        $companyId = $this->companyId($request);
        $item = Item::where('company_id', $companyId)->where('track_stock', true)->findOrFail($data['item_id']);
        InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['warehouse_id']);
        if ($data['source'] === 'supplier') {
            DB::transaction(function () use ($inventory, $companyId, $item, $data, $request) {
                $inventory->adjustOut($companyId, $item->id, $data['warehouse_id'], $data['quantity'], $request->user()->id, 'supplier_return', null, $data['reason'], 'supplier_return');
            });

            return response()->json(['success' => true, 'message' => 'Supplier return posted as an outbound stock movement.']);
        }

        $batch = $inventory->receive([
            'company_id' => $companyId, 'item_id' => $item->id, 'warehouse_id' => $data['warehouse_id'],
            'quantity' => $data['quantity'], 'unit_cost' => $data['unit_cost'] ?? 0,
            'batch_number' => $data['batch_number'] ?? null, 'expiry_date' => $data['expiry_date'] ?? null,
            'reference' => ucfirst($data['source']).' return: '.$data['reason'],
        ], $request->user()->id, 'return_'.$data['source']);

        return response()->json(['data' => $batch], 201);
    }

    public function requisitions(Request $request)
    {
        $this->authorizeInventory();
        $query = DB::table('inventory_requisitions as r')->where('r.company_id', $this->companyId($request))->orderByDesc('r.id');
        $rows = $request->boolean('all') ? $query->get() : $query->paginate(25);
        foreach ($rows as $row) {
            $row->lines = DB::table('inventory_requisition_lines as l')->join('items as i', 'i.id', '=', 'l.item_id')->where('l.requisition_id', $row->id)->select('l.*', 'i.name as item_name')->get();
        }

        return $request->boolean('all') ? response()->json(['data' => $rows]) : response()->json($rows);
    }

    public function storeRequisition(Request $request)
    {
        $this->authorizeInventory();
        $data = $request->validate([
            'warehouse_id' => 'required|integer', 'department' => 'required|string|max:150',
            'purpose' => 'nullable|string', 'lines' => 'required|array|min:1',
            'lines.*.item_id' => 'required|integer', 'lines.*.quantity_requested' => 'required|numeric|min:0.001',
        ]);
        $companyId = $this->companyId($request);
        InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['warehouse_id']);
        foreach ($data['lines'] as $line) {
            abort_unless(Item::where('company_id', $companyId)->where('id', $line['item_id'])->where('track_stock', true)->exists(), 422, 'Select stock-tracked products only.');
        }
        $id = DB::transaction(function () use ($data, $companyId, $request) {
            $id = DB::table('inventory_requisitions')->insertGetId([
                'company_id' => $companyId, 'warehouse_id' => $data['warehouse_id'],
                'department' => $data['department'], 'request_number' => 'REQ-TMP-'.uniqid(),
                'status' => 'submitted', 'purpose' => $data['purpose'] ?? null,
                'requested_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('inventory_requisitions')->where('id', $id)->update(['request_number' => 'REQ-'.now()->format('Ymd').'-'.str_pad($id, 5, '0', STR_PAD_LEFT)]);
            foreach ($data['lines'] as $line) {
                DB::table('inventory_requisition_lines')->insert([
                    'requisition_id' => $id, 'item_id' => $line['item_id'],
                    'quantity_requested' => $line['quantity_requested'], 'quantity_issued' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $id;
        });

        return response()->json(['data' => DB::table('inventory_requisitions')->find($id)], 201);
    }

    public function approveRequisition(Request $request, $id)
    {
        $this->authorizeInventory(true);
        $row = DB::table('inventory_requisitions')->where('company_id', $this->companyId($request))->where('id', $id)->first();
        abort_unless($row && $row->status === 'submitted', 422, 'Only submitted requisitions can be approved.');
        DB::table('inventory_requisitions')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function fulfillRequisition(Request $request, $id, InventoryService $inventory)
    {
        $this->authorizeInventory(true);
        $data = $request->validate(['lines' => 'required|array|min:1', 'lines.*.line_id' => 'required|integer', 'lines.*.quantity' => 'required|numeric|min:0.001']);
        $companyId = $this->companyId($request);
        DB::transaction(function () use ($data, $id, $companyId, $inventory, $request) {
            $requisition = DB::table('inventory_requisitions')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($requisition && in_array($requisition->status, ['approved', 'partially_fulfilled'], true), 422, 'Requisition must be approved before issue.');
            foreach ($data['lines'] as $line) {
                $row = DB::table('inventory_requisition_lines')->where('requisition_id', $id)->where('id', $line['line_id'])->lockForUpdate()->first();
                abort_unless($row, 422, 'Requisition line not found.');
                $outstanding = round((float) $row->quantity_requested - (float) $row->quantity_issued, 3);
                abort_unless((float) $line['quantity'] <= $outstanding, 422, 'Issue quantity exceeds the outstanding request.');
                $inventory->issue($companyId, $row->item_id, $requisition->warehouse_id, $line['quantity'], 'department_issue', $request->user()->id, 'requisition', $id, 'Issue to '.$requisition->department);
                DB::table('inventory_requisition_lines')->where('id', $row->id)->update(['quantity_issued' => DB::raw('quantity_issued + '.(float) $line['quantity']), 'updated_at' => now()]);
            }
            $remaining = DB::table('inventory_requisition_lines')->where('requisition_id', $id)->whereRaw('quantity_issued < quantity_requested')->exists();
            DB::table('inventory_requisitions')->where('id', $id)->update(['status' => $remaining ? 'partially_fulfilled' : 'fulfilled', 'updated_at' => now()]);
        });

        return response()->json(['success' => true]);
    }

    public function stocktakes(Request $request)
    {
        $this->authorizeInventory();
        $query = DB::table('inventory_stocktakes as s')->join('inventory_warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('s.company_id', $this->companyId($request))->select('s.*', 'w.name as warehouse_name')->orderByDesc('s.id');
        $rows = $request->boolean('all') ? $query->get() : $query->paginate(25);
        foreach ($rows as $row) {
            $row->lines = DB::table('inventory_stocktake_lines as l')->join('items as i', 'i.id', '=', 'l.item_id')->where('l.stocktake_id', $row->id)->select('l.*', 'i.name as item_name')->get();
        }

        return $request->boolean('all') ? response()->json(['data' => $rows]) : response()->json($rows);
    }

    public function createStocktake(Request $request)
    {
        $this->authorizeInventory(true);
        $data = $request->validate(['warehouse_id' => 'required|integer', 'notes' => 'nullable|string']);
        $companyId = $this->companyId($request);
        $warehouse = InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['warehouse_id']);
        $id = DB::transaction(function () use ($data, $companyId, $warehouse, $request) {
            $id = DB::table('inventory_stocktakes')->insertGetId([
                'company_id' => $companyId, 'warehouse_id' => $warehouse->id,
                'stocktake_number' => 'STK-TMP-'.uniqid(), 'status' => 'counting',
                'notes' => $data['notes'] ?? null, 'created_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('inventory_stocktakes')->where('id', $id)->update(['stocktake_number' => 'STK-'.now()->format('Ymd').'-'.str_pad($id, 5, '0', STR_PAD_LEFT)]);
            $items = Item::where('company_id', $companyId)->where('track_stock', true)
                ->leftJoin('inventory_batches as b', function ($join) use ($warehouse) {
                    $join->on('b.item_id', '=', 'items.id')->where('b.warehouse_id', '=', $warehouse->id);
                })
                ->select('items.id as item_id', DB::raw('COALESCE(SUM(b.quantity_on_hand), 0) as expected'))
                ->groupBy('items.id')->get();
            foreach ($items as $item) {
                DB::table('inventory_stocktake_lines')->insert([
                    'stocktake_id' => $id, 'item_id' => $item->item_id,
                    'expected_quantity' => $item->expected, 'counted_quantity' => null, 'variance' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $id;
        });

        return response()->json(['data' => DB::table('inventory_stocktakes')->find($id)], 201);
    }

    public function recordStocktakeCounts(Request $request, $id)
    {
        $this->authorizeInventory(true);
        $data = $request->validate(['lines' => 'required|array|min:1', 'lines.*.line_id' => 'required|integer', 'lines.*.counted_quantity' => 'required|numeric|min:0']);
        $companyId = $this->companyId($request);
        DB::transaction(function () use ($id, $data, $companyId) {
            $session = DB::table('inventory_stocktakes')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($session && $session->status === 'counting', 422, 'Stocktake is not open for counting.');
            foreach ($data['lines'] as $line) {
                $row = DB::table('inventory_stocktake_lines')->where('stocktake_id', $id)->where('id', $line['line_id'])->first();
                abort_unless($row, 422, 'Stocktake line not found.');
                DB::table('inventory_stocktake_lines')->where('id', $row->id)->update([
                    'counted_quantity' => $line['counted_quantity'],
                    'variance' => round((float) $line['counted_quantity'] - (float) $row->expected_quantity, 3),
                    'updated_at' => now(),
                ]);
            }
            $pending = DB::table('inventory_stocktake_lines')->where('stocktake_id', $id)->whereNull('counted_quantity')->exists();
            if (! $pending) {
                DB::table('inventory_stocktakes')->where('id', $id)->update(['status' => 'counted', 'updated_at' => now()]);
            }
        });

        return response()->json(['success' => true]);
    }

    public function postStocktake(Request $request, $id, InventoryService $inventory)
    {
        $this->authorizeInventory(true);
        $companyId = $this->companyId($request);
        DB::transaction(function () use ($id, $companyId, $inventory, $request) {
            $session = DB::table('inventory_stocktakes')->where('company_id', $companyId)->where('id', $id)->lockForUpdate()->first();
            abort_unless($session && $session->status === 'counted', 422, 'All counts must be recorded before posting.');
            $lines = DB::table('inventory_stocktake_lines')->where('stocktake_id', $id)->get();
            foreach ($lines as $line) {
                $variance = round((float) $line->counted_quantity - (float) $line->expected_quantity, 3);
                if ($variance > 0) {
                    $inventory->adjustIn(['company_id' => $companyId, 'item_id' => $line->item_id, 'warehouse_id' => $session->warehouse_id, 'quantity' => $variance, 'reference' => 'Stocktake '.$session->stocktake_number], $request->user()->id);
                } elseif ($variance < 0) {
                    $inventory->adjustOut($companyId, $line->item_id, $session->warehouse_id, abs($variance), $request->user()->id, 'stocktake', $id, 'Stocktake variance');
                }
            }
            DB::table('inventory_stocktakes')->where('id', $id)->update(['status' => 'posted', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'posted_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['success' => true]);
    }
}

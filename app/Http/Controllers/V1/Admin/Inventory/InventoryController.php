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

class InventoryController extends Controller
{
    private function guardInventory($ability = 'view-inventory')
    {
        abort_unless(BouncerFacade::can($ability, InventoryWarehouse::class), 403);
    }

    private function companyId(Request $request)
    {
        return (int) $request->header('company');
    }

    public function dashboard(Request $request)
    {
        $this->guardInventory();
        $companyId = $this->companyId($request);

        $trackedItems = Item::where('company_id', $companyId)->where('track_stock', true)->get();
        $stockByItem = InventoryBatch::where('company_id', $companyId)
            ->where(function ($query) {
                $query->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>=', now()->toDateString());
            })
            ->select(['item_id', DB::raw('SUM(quantity_on_hand) as on_hand')])
            ->groupBy('item_id')
            ->pluck('on_hand', 'item_id');

        $lowStock = [];

        foreach ($trackedItems as $item) {
            $onHand = (float) $stockByItem->get($item->id, 0);
            $onOrder = (float) DB::table('inventory_purchase_order_lines as l')
                ->join('inventory_purchase_orders as po', 'po.id', '=', 'l.purchase_order_id')
                ->where('po.company_id', $companyId)
                ->whereIn('po.status', ['approved', 'partially_received'])
                ->where('l.item_id', $item->id)
                ->selectRaw('COALESCE(SUM(l.quantity_ordered - l.quantity_received), 0) as outstanding')
                ->value('outstanding');
            $reorderPoint = (float) $item->reorder_level + (float) $item->safety_stock;

            if ($onHand + $onOrder <= $reorderPoint) {
                $target = (float) $item->max_stock_level > 0 ? (float) $item->max_stock_level : $reorderPoint;
                $lowStock[] = [
                    'item_id' => $item->id,
                    'name' => $item->name,
                    'on_hand' => $onHand,
                    'on_order' => $onOrder,
                    'reorder_level' => (float) $item->reorder_level,
                    'safety_stock' => (float) $item->safety_stock,
                    'reorder_point' => $reorderPoint,
                    'max_stock_level' => (float) $item->max_stock_level,
                    'lead_time_days' => (int) $item->lead_time_days,
                    'suggested_order_quantity' => max(0, round($target - $onHand - $onOrder, 3)),
                ];
            }
        }

        $stockSummary = InventoryBatch::where('company_id', $companyId)
            ->selectRaw('COUNT(*) as batch_count, COALESCE(SUM(quantity_on_hand), 0) as stock_units, COALESCE(SUM(quantity_on_hand * unit_cost), 0) as stock_value')
            ->first();

        return response()->json([
            'tracked_items' => $trackedItems->count(),
            'warehouse_count' => InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->count(),
            'pending_requisitions' => DB::table('inventory_requisitions')->where('company_id', $companyId)->whereIn('status', ['submitted', 'approved', 'partially_fulfilled'])->count(),
            'pending_purchase_orders' => DB::table('inventory_purchase_orders')->where('company_id', $companyId)->whereIn('status', ['draft', 'approved', 'partially_received'])->count(),
            'in_transit_transfers' => DB::table('inventory_transfers')->where('company_id', $companyId)->where('status', 'dispatched')->count(),
            'batch_count' => (int) $stockSummary->batch_count,
            'stock_units' => (float) $stockSummary->stock_units,
            'stock_value' => (int) round((float) $stockSummary->stock_value),
            'low_stock' => $lowStock,
            'expiring_batches' => InventoryBatch::with(['item', 'warehouse'])
                ->where('company_id', $companyId)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', now()->addDays(90)->toDateString())
                ->where('quantity_on_hand', '>', 0)
                ->orderBy('expiry_date')
                ->limit(100)
                ->get(),
        ]);
    }

    public function updateItemSettings(Request $request, $itemId)
    {
        $this->guardInventory('manage-inventory');
        $data = $request->validate([
            'track_stock' => 'required|boolean',
            'reorder_level' => 'nullable|numeric|min:0',
            'max_stock_level' => 'nullable|numeric|min:0',
            'safety_stock' => 'nullable|numeric|min:0',
            'lead_time_days' => 'nullable|integer|min:0|max:3650',
            'barcode' => 'nullable|string|max:100',
        ]);
        $item = Item::where('company_id', $this->companyId($request))->findOrFail($itemId);
        $item->track_stock = $data['track_stock'];
        $item->reorder_level = $data['reorder_level'] ?? 0;
        $item->max_stock_level = $data['max_stock_level'] ?? 0;
        $item->safety_stock = $data['safety_stock'] ?? 0;
        $item->lead_time_days = $data['lead_time_days'] ?? 0;
        $item->barcode = $data['barcode'] ?? null;
        $item->save();

        return response()->json(['data' => $item]);
    }

    public function warehouses(Request $request)
    {
        $this->guardInventory();

        return response()->json([
            'data' => InventoryWarehouse::where('company_id', $this->companyId($request))
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function storeWarehouse(Request $request)
    {
        $this->guardInventory('manage-inventory');

        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:40',
            'location' => 'nullable|string|max:255',
            'is_default' => 'nullable|boolean',
        ]);

        $companyId = $this->companyId($request);

        $warehouse = DB::transaction(function () use ($data, $companyId) {
            if (! empty($data['is_default'])) {
                InventoryWarehouse::where('company_id', $companyId)->update(['is_default' => false]);
            }

            return InventoryWarehouse::create([
                'company_id' => $companyId,
                'name' => $data['name'],
                'code' => strtoupper($data['code']),
                'location' => $data['location'] ?? null,
                'is_default' => ! empty($data['is_default']),
                'is_active' => true,
            ]);
        });

        return response()->json(['data' => $warehouse], 201);
    }

    public function batches(Request $request)
    {
        $this->guardInventory();
        $query = InventoryBatch::with(['item', 'warehouse'])
            ->where('company_id', $this->companyId($request));

        if ($request->filled('item_id')) {
            $query->where('item_id', $request->item_id);
        }
        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->warehouse_id);
        }

        $query->orderBy('expiry_date');

        return $request->boolean('all')
            ? response()->json(['data' => $query->get()])
            : response()->json($query->paginate(25));
    }

    public function receive(Request $request, InventoryService $inventory)
    {
        $this->guardInventory('manage-inventory');

        $data = $request->validate([
            'item_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.001',
            'unit_cost' => 'nullable|integer|min:0',
            'batch_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date|after_or_equal:today',
            'received_at' => 'nullable|date',
            'supplier_name' => 'nullable|string|max:255',
            'reference' => 'nullable|string|max:255',
            'delivery_note_number' => 'nullable|string|max:100',
            'invoice_number' => 'nullable|string|max:100',
            'accepted_quantity' => 'nullable|numeric|min:0',
            'inspection_notes' => 'nullable|string|max:1000',
        ]);

        $companyId = $this->companyId($request);
        $item = Item::where('company_id', $companyId)->findOrFail($data['item_id']);
        abort_unless($item->track_stock, 422, 'Enable stock tracking on this item first.');

        $warehouse = InventoryWarehouse::where('company_id', $companyId)
            ->where('is_active', true)
            ->findOrFail($data['warehouse_id']);
        $accepted = array_key_exists('accepted_quantity', $data) ? (float) $data['accepted_quantity'] : (float) $data['quantity'];
        abort_unless($accepted <= (float) $data['quantity'], 422, 'Accepted quantity cannot exceed delivered quantity.');
        $data['company_id'] = $companyId;

        $batch = DB::transaction(function () use ($data, $accepted, $companyId, $warehouse, $item, $inventory, $request) {
            $receiptId = DB::table('inventory_goods_receipts')->insertGetId([
                'company_id' => $companyId, 'purchase_order_id' => null, 'warehouse_id' => $warehouse->id,
                'receipt_number' => 'GRN-TMP-'.uniqid(), 'delivery_note_number' => $data['delivery_note_number'] ?? null,
                'invoice_number' => $data['invoice_number'] ?? null,
                'supplier_name' => $data['supplier_name'] ?? null, 'status' => 'posted',
                'notes' => $data['inspection_notes'] ?? null, 'received_by' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $receiptNumber = 'GRN-'.now()->format('Ymd').'-'.str_pad($receiptId, 5, '0', STR_PAD_LEFT);
            DB::table('inventory_goods_receipts')->where('id', $receiptId)->update(['receipt_number' => $receiptNumber]);

            if ($accepted > 0) {
                $batch = $inventory->receive(array_merge($data, ['reference' => $receiptNumber]), $request->user()->id, 'receipt');
            } else {
                $batch = null;
            }
            DB::table('inventory_goods_receipt_lines')->insert([
                'goods_receipt_id' => $receiptId, 'item_id' => $item->id,
                'batch_number' => $data['batch_number'] ?? null, 'expiry_date' => $data['expiry_date'] ?? null,
                'quantity_delivered' => $data['quantity'], 'quantity_accepted' => $accepted,
                'quantity_rejected' => round((float) $data['quantity'] - $accepted, 3),
                'unit_cost' => $data['unit_cost'] ?? 0, 'inspection_notes' => $data['inspection_notes'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $batch;
        });

        return response()->json(['data' => $batch, 'goods_receipt_number' => DB::table('inventory_goods_receipts')->where('company_id', $companyId)->orderByDesc('id')->value('receipt_number')], 201);
    }

    public function adjust(Request $request, InventoryService $inventory)
    {
        $this->guardInventory('manage-inventory');

        $data = $request->validate([
            'item_id' => 'required|integer',
            'warehouse_id' => 'required|integer',
            'direction' => 'required|in:IN,OUT',
            'quantity' => 'required|numeric|min:0.001',
            'reason' => 'required|string|max:255',
            'batch_number' => 'nullable|string|max:100',
            'expiry_date' => 'nullable|date',
            'unit_cost' => 'nullable|integer|min:0',
        ]);

        $companyId = $this->companyId($request);
        $item = Item::where('company_id', $companyId)->findOrFail($data['item_id']);
        abort_unless($item->track_stock, 422, 'Enable stock tracking on this item first.');

        InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['warehouse_id']);

        if ($data['direction'] === 'IN') {
            $inventory->adjustIn([
                'company_id' => $companyId,
                'item_id' => $item->id,
                'warehouse_id' => $data['warehouse_id'],
                'quantity' => $data['quantity'],
                'unit_cost' => $data['unit_cost'] ?? 0,
                'batch_number' => $data['batch_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'reference' => 'Adjustment: '.$data['reason'],
            ], $request->user()->id);
        } else {
            DB::transaction(function () use ($inventory, $data, $companyId, $request, $item) {
                $inventory->adjustOut(
                    $companyId,
                    $item->id,
                    $data['warehouse_id'],
                    $data['quantity'],
                    $request->user()->id,
                    'adjustment',
                    null,
                    $data['reason'],
                    'adjustment_out'
                );
            });
        }

        return response()->json(['success' => true]);
    }

    public function transfer(Request $request, InventoryService $inventory)
    {
        $this->guardInventory('manage-inventory');

        $data = $request->validate([
            'item_id' => 'required|integer',
            'from_warehouse_id' => 'required|integer|different:to_warehouse_id',
            'to_warehouse_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.001',
            'notes' => 'nullable|string|max:255',
        ]);

        $companyId = $this->companyId($request);
        $item = Item::where('company_id', $companyId)->findOrFail($data['item_id']);
        abort_unless($item->track_stock, 422, 'Enable stock tracking on this item first.');

        InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['from_warehouse_id']);
        InventoryWarehouse::where('company_id', $companyId)->where('is_active', true)->findOrFail($data['to_warehouse_id']);

        $data['company_id'] = $companyId;
        $transfer = $inventory->transfer($data, $request->user()->id);

        return response()->json(['data' => $transfer], 201);
    }

    public function transfers(Request $request)
    {
        $this->guardInventory();
        $query = DB::table('inventory_transfers as t')
            ->join('items as i', 'i.id', '=', 't.item_id')
            ->join('inventory_warehouses as source', 'source.id', '=', 't.from_warehouse_id')
            ->join('inventory_warehouses as destination', 'destination.id', '=', 't.to_warehouse_id')
            ->where('t.company_id', $this->companyId($request))
            ->select('t.*', 'i.name as item_name', 'source.name as from_warehouse_name', 'destination.name as to_warehouse_name')
            ->orderByDesc('t.id');

        return $request->boolean('all')
            ? response()->json(['data' => $query->get()])
            : response()->json($query->paginate(25));
    }

    public function reports(Request $request)
    {
        $this->guardInventory();
        $companyId = $this->companyId($request);

        $valuation = InventoryBatch::with(['item', 'warehouse'])
            ->where('company_id', $companyId)
            ->select('item_id', 'warehouse_id', DB::raw('SUM(quantity_on_hand) as quantity_on_hand'), DB::raw('SUM(quantity_on_hand * unit_cost) as stock_value'))
            ->groupBy('item_id', 'warehouse_id')
            ->get();

        $departmentConsumption = InventoryMovement::where('inventory_movements.company_id', $companyId)
            ->where('inventory_movements.type', 'department_issue')
            ->leftJoin('inventory_requisitions as r', function ($join) {
                $join->on('r.id', '=', 'inventory_movements.reference_id')
                    ->where('inventory_movements.reference_type', '=', 'requisition');
            })
            ->join('items as i', 'i.id', '=', 'inventory_movements.item_id')
            ->select('r.department', 'i.name as item_name', DB::raw('SUM(inventory_movements.quantity) as quantity_issued'))
            ->groupBy('r.department', 'i.name')
            ->orderBy('r.department')
            ->get();

        $movementSummary = InventoryMovement::where('company_id', $companyId)
            ->select('type', 'direction', DB::raw('COUNT(*) as transactions'), DB::raw('SUM(quantity) as quantity'))
            ->groupBy('type', 'direction')
            ->orderBy('type')
            ->get();

        return response()->json([
            'stock_valuation' => $valuation,
            'department_consumption' => $departmentConsumption,
            'movement_summary' => $movementSummary,
        ]);
    }

    public function movements(Request $request)
    {
        $this->guardInventory();

        $query = InventoryMovement::with(['item', 'warehouse', 'batch', 'creator'])
            ->where('company_id', $this->companyId($request))
            ->latest();

        return $request->boolean('all')
            ? response()->json(['data' => $query->get()])
            : response()->json($query->paginate(50));
    }
}

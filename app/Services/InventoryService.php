<?php

namespace Crater\Services;

use Crater\Models\InventoryBatch;
use Crater\Models\InventoryMovement;
use Crater\Models\InventoryWarehouse;
use Crater\Models\Invoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function receive(array $data, $userId, $movementType = 'receipt')
    {
        return DB::transaction(function () use ($data, $userId, $movementType) {
            $batch = InventoryBatch::create([
                'company_id' => $data['company_id'],
                'item_id' => $data['item_id'],
                'warehouse_id' => $data['warehouse_id'],
                'batch_number' => $data['batch_number'] ?? null,
                'received_at' => $data['received_at'] ?? now()->toDateString(),
                'expiry_date' => $data['expiry_date'] ?? null,
                'quantity_received' => $data['quantity'],
                'quantity_on_hand' => $data['quantity'],
                'unit_cost' => $data['unit_cost'] ?? 0,
                'supplier_name' => $data['supplier_name'] ?? null,
                'reference' => $data['reference'] ?? null,
            ]);

            $this->recordMovement($batch, $movementType, 'IN', $data['quantity'], $userId, $data['reference'] ?? null);

            return $batch->load(['item', 'warehouse']);
        });
    }

    public function adjustIn(array $data, $userId)
    {
        $data['batch_number'] = $data['batch_number'] ?? null;
        $data['received_at'] = now()->toDateString();

        return $this->receive($data, $userId, 'adjustment_in');
    }

    private function recordMovement(InventoryBatch $batch, $type, $direction, $quantity, $userId, $notes = null)
    {
        return InventoryMovement::create([
            'company_id' => $batch->company_id,
            'item_id' => $batch->item_id,
            'warehouse_id' => $batch->warehouse_id,
            'batch_id' => $batch->id,
            'type' => $type,
            'direction' => $direction,
            'quantity' => $quantity,
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }

    public function issue($companyId, $itemId, $warehouseId, $quantity, $type, $userId, $referenceType = null, $referenceId = null, $notes = null)
    {
        $remaining = round((float) $quantity, 3);

        $batches = InventoryBatch::where('company_id', $companyId)
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('quantity_on_hand', '>', 0)
            ->where(function ($query) {
                $query->whereNull('expiry_date')
                    ->orWhereDate('expiry_date', '>=', now()->toDateString());
            })
            ->orderByRaw('expiry_date IS NULL ASC')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $available = (float) $batch->quantity_on_hand;
            $take = min($available, $remaining);
            $batch->quantity_on_hand = round($available - $take, 3);
            $batch->save();

            InventoryMovement::create([
                'company_id' => $companyId,
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'batch_id' => $batch->id,
                'type' => $type,
                'direction' => 'OUT',
                'quantity' => $take,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Insufficient unexpired stock. Short by '.$remaining.'.'],
            ]);
        }
    }

    public function adjustOut($companyId, $itemId, $warehouseId, $quantity, $userId, $referenceType = null, $referenceId = null, $notes = null, $type = 'stocktake_adjustment')
    {
        $remaining = round((float) $quantity, 3);
        $batches = InventoryBatch::where('company_id', $companyId)
            ->where('item_id', $itemId)
            ->where('warehouse_id', $warehouseId)
            ->where('quantity_on_hand', '>', 0)
            ->orderByRaw('expiry_date IS NULL ASC')
            ->orderBy('expiry_date')
            ->orderBy('received_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min((float) $batch->quantity_on_hand, $remaining);
            $batch->quantity_on_hand = round((float) $batch->quantity_on_hand - $take, 3);
            $batch->save();
            InventoryMovement::create([
                'company_id' => $companyId, 'item_id' => $itemId,
                'warehouse_id' => $warehouseId, 'batch_id' => $batch->id,
                'type' => $type, 'direction' => 'OUT', 'quantity' => $take,
                'reference_type' => $referenceType, 'reference_id' => $referenceId,
                'notes' => $notes, 'created_by' => $userId,
            ]);
            $remaining = round($remaining - $take, 3);
        }

        if ($remaining > 0) {
            throw ValidationException::withMessages([
                'quantity' => ['The stocktake reduction exceeds the recorded on-hand quantity by '.$remaining.'.'],
            ]);
        }
    }

    public function transfer(array $data, $userId)
    {
        return DB::transaction(function () use ($data, $userId) {
            $transferId = DB::table('inventory_transfers')->insertGetId([
                'company_id' => $data['company_id'], 'transfer_number' => 'TRF-TMP-'.uniqid(),
                'item_id' => $data['item_id'], 'from_warehouse_id' => $data['from_warehouse_id'],
                'to_warehouse_id' => $data['to_warehouse_id'], 'quantity' => $data['quantity'],
                'status' => 'completed', 'notes' => $data['notes'] ?? null,
                'created_by' => $userId, 'dispatched_at' => now(), 'received_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $transferNumber = 'TRF-'.now()->format('Ymd').'-'.str_pad($transferId, 5, '0', STR_PAD_LEFT);
            DB::table('inventory_transfers')->where('id', $transferId)->update(['transfer_number' => $transferNumber]);

            $remaining = round((float) $data['quantity'], 3);
            $batches = InventoryBatch::where('company_id', $data['company_id'])
                ->where('item_id', $data['item_id'])
                ->where('warehouse_id', $data['from_warehouse_id'])
                ->where('quantity_on_hand', '>', 0)
                ->where(function ($query) {
                    $query->whereNull('expiry_date')
                        ->orWhereDate('expiry_date', '>=', now()->toDateString());
                })
                ->orderByRaw('expiry_date IS NULL ASC')
                ->orderBy('expiry_date')
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($batches as $source) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min((float) $source->quantity_on_hand, $remaining);
                $source->quantity_on_hand = round((float) $source->quantity_on_hand - $take, 3);
                $source->save();

                $destination = InventoryBatch::create([
                    'company_id' => $data['company_id'],
                    'item_id' => $data['item_id'],
                    'warehouse_id' => $data['to_warehouse_id'],
                    'batch_number' => $source->batch_number,
                    'received_at' => now()->toDateString(),
                    'expiry_date' => $source->expiry_date,
                    'quantity_received' => $take,
                    'quantity_on_hand' => $take,
                    'unit_cost' => $source->unit_cost,
                    'supplier_name' => $source->supplier_name,
                    'reference' => 'Transfer from warehouse '.$data['from_warehouse_id'],
                ]);

                foreach ([
                    [$source, 'transfer_out', 'OUT'],
                    [$destination, 'transfer_in', 'IN'],
                ] as $entry) {
                    InventoryMovement::create([
                        'company_id' => $data['company_id'],
                        'item_id' => $data['item_id'],
                        'warehouse_id' => $entry[0]->warehouse_id,
                        'batch_id' => $entry[0]->id,
                        'type' => $entry[1],
                        'direction' => $entry[2],
                        'quantity' => $take,
                        'reference_type' => 'transfer',
                        'reference_id' => $transferId,
                        'notes' => $data['notes'] ?? null,
                        'created_by' => $userId,
                    ]);
                }

                $remaining = round($remaining - $take, 3);
            }

            if ($remaining > 0) {
                throw ValidationException::withMessages([
                    'quantity' => ['Insufficient unexpired stock in the source store. Short by '.$remaining.'.'],
                ]);
            }

            return DB::table('inventory_transfers')->where('id', $transferId)->first();
        });
    }

    public function issueInvoice(Invoice $invoice, $userId = null)
    {
        if ($invoice->stock_issued_at) {
            return $invoice;
        }

        return DB::transaction(function () use ($invoice, $userId) {
            $warehouse = InventoryWarehouse::where('company_id', $invoice->company_id)
                ->where('is_active', true)
                ->where('is_default', true)
                ->first();

            if (! $warehouse) {
                $warehouse = InventoryWarehouse::where('company_id', $invoice->company_id)
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->first();
            }

            $invoice->loadMissing('items.item');

            foreach ($invoice->items as $invoiceItem) {
                $item = $invoiceItem->item;

                if (! $item || ! $item->track_stock) {
                    continue;
                }

                if (! $warehouse) {
                    throw ValidationException::withMessages([
                        'inventory' => ['Set up an active inventory store before issuing an invoice containing stock-tracked items.'],
                    ]);
                }

                $this->issue(
                    $invoice->company_id,
                    $item->id,
                    $warehouse->id,
                    $invoiceItem->quantity,
                    'invoice_issue',
                    $userId,
                    'invoice',
                    $invoice->id,
                    'Invoice '.$invoice->invoice_number
                );
            }

            $invoice->stock_issued_at = now();
            $invoice->save();

            return $invoice;
        });
    }

    public function reverseInvoice(Invoice $invoice, $userId = null)
    {
        if (! $invoice->stock_issued_at) {
            return $invoice;
        }

        return DB::transaction(function () use ($invoice, $userId) {
            $issues = InventoryMovement::where('company_id', $invoice->company_id)
                ->where('reference_type', 'invoice')
                ->where('reference_id', $invoice->id)
                ->where('type', 'invoice_issue')
                ->where('direction', 'OUT')
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('inventory_movements as reversals')
                        ->whereColumn('reversals.reverses_movement_id', 'inventory_movements.id');
                })
                ->get();

            foreach ($issues as $issue) {
                if (! $issue->batch_id) {
                    continue;
                }

                $batch = InventoryBatch::where('company_id', $invoice->company_id)
                    ->lockForUpdate()
                    ->find($issue->batch_id);

                if (! $batch) {
                    continue;
                }

                $batch->quantity_on_hand = round((float) $batch->quantity_on_hand + (float) $issue->quantity, 3);
                $batch->save();

                InventoryMovement::create([
                    'company_id' => $invoice->company_id,
                    'item_id' => $issue->item_id,
                    'warehouse_id' => $issue->warehouse_id,
                    'batch_id' => $batch->id,
                    'type' => 'invoice_return',
                    'direction' => 'IN',
                    'quantity' => $issue->quantity,
                    'reference_type' => 'invoice',
                    'reference_id' => $invoice->id,
                    'reverses_movement_id' => $issue->id,
                    'notes' => 'Reversal of invoice '.$invoice->invoice_number,
                    'created_by' => $userId,
                ]);
            }

            $invoice->stock_issued_at = null;
            $invoice->save();

            return $invoice;
        });
    }
}

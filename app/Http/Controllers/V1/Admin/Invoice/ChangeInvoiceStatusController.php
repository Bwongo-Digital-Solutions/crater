<?php

namespace Crater\Http\Controllers\V1\Admin\Invoice;

use Crater\Http\Controllers\Controller;
use Crater\Models\Invoice;
use Crater\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChangeInvoiceStatusController extends Controller
{
    /**
    * Handle the incoming request.
    *
    * @param  \Illuminate\Http\Request  $request
    * @return \Illuminate\Http\JsonResponse
    */
    public function __invoke(Request $request, Invoice $invoice, InventoryService $inventory)
    {
        $this->authorize('send invoice', $invoice);

        if ($request->status == Invoice::STATUS_SENT) {
            DB::transaction(function () use ($request, $invoice, $inventory) {
                $invoice->status = Invoice::STATUS_SENT;
                $invoice->sent = true;
                $invoice->save();
                $inventory->issueInvoice($invoice, $request->user()->id);
            });
        } elseif ($request->status == Invoice::STATUS_COMPLETED) {
            DB::transaction(function () use ($request, $invoice, $inventory) {
                $invoice->status = Invoice::STATUS_COMPLETED;
                $invoice->paid_status = Invoice::STATUS_PAID;
                $invoice->due_amount = 0;
                $invoice->save();
                $inventory->issueInvoice($invoice, $request->user()->id);
            });
        }

        return response()->json([
            'success' => true,
        ]);
    }
}

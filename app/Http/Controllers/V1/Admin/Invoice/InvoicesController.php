<?php

namespace Crater\Http\Controllers\V1\Admin\Invoice;

use Crater\Http\Controllers\Controller;
use Crater\Http\Requests;
use Crater\Http\Requests\DeleteInvoiceRequest;
use Crater\Http\Resources\InvoiceResource;
use Crater\Jobs\GenerateInvoicePdfJob;
use Crater\Models\Invoice;
use Crater\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InvoicesController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Invoice::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $invoices = Invoice::whereCompany()
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->applyFilters($request->all())
            ->select('invoices.*', 'customers.name')
            ->latest()
            ->paginateData($limit);

        return (InvoiceResource::collection($invoices))
            ->additional(['meta' => [
                'invoice_total_count' => Invoice::whereCompany()->count(),
            ]]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Requests\InvoicesRequest $request, InventoryService $inventory)
    {
        $this->authorize('create', Invoice::class);

        $invoice = DB::transaction(function () use ($request, $inventory) {
            $created = Invoice::createInvoice($request);

            if ($request->has('invoiceSend')) {
                $inventory->issueInvoice($created, $request->user()->id);
            }

            return $created;
        });

        if ($request->has('invoiceSend')) {
            $invoice->send($request->subject, $request->body);
        }

        GenerateInvoicePdfJob::dispatch($invoice);

        return new InvoiceResource($invoice);
    }

    /**
     * Display the specified resource.
     *
     * @param  \Crater\Models\Invoice $invoice
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        return new InvoiceResource($invoice);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request $request
     * @param  Invoice $invoice
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Requests\InvoicesRequest $request, Invoice $invoice, InventoryService $inventory)
    {
        $this->authorize('update', $invoice);

        $wasStockIssued = (bool) $invoice->stock_issued_at;

        $invoice = DB::transaction(function () use ($request, $invoice, $inventory, $wasStockIssued) {
            $updated = $invoice->updateInvoice($request);

            if (! is_string($updated) && $wasStockIssued) {
                $inventory->reverseInvoice($updated, $request->user()->id);
                $inventory->issueInvoice($updated, $request->user()->id);
            }

            return $updated;
        });

        if (is_string($invoice)) {
            return respondJson($invoice, $invoice);
        }

        GenerateInvoicePdfJob::dispatch($invoice, true);

        return new InvoiceResource($invoice);
    }

    /**
     * delete the specified resources in storage.
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function delete(DeleteInvoiceRequest $request, InventoryService $inventory)
    {
        $this->authorize('delete multiple invoices');

        DB::transaction(function () use ($request, $inventory) {
            $invoices = Invoice::whereCompany()->whereIn('invoices.id', $request->ids)->get();

            foreach ($invoices as $invoice) {
                $inventory->reverseInvoice($invoice, $request->user()->id);
            }

            Invoice::deleteInvoices($request->ids);
        });

        return response()->json([
            'success' => true,
        ]);
    }
}

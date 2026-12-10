<template>
  <BasePage>
    <BasePageHeader title="Inventory">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem title="Home" to="dashboard" />
        <BaseBreadcrumbItem title="Inventory" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
        <BaseButton variant="primary-outline" @click="printActiveSection">Print this section</BaseButton>
        <BaseButton variant="primary-outline" @click="printAllTransactions">Print all transactions</BaseButton>
        <BaseButton variant="primary-outline" :loading="loading" @click="loadData">Refresh</BaseButton>
      </template>
    </BasePageHeader>

    <div v-if="message" class="p-3 mt-5 text-sm rounded bg-blue-50 text-blue-800">{{ message }}</div>

    <nav class="flex gap-2 mt-6 overflow-x-auto border-b border-gray-200" aria-label="Inventory sections">
      <button v-for="tab in tabs" :key="tab.id" type="button"
        class="px-4 py-3 text-sm font-medium whitespace-nowrap border-b-2 transition-colors"
        :class="activeTab === tab.id ? 'border-primary-500 text-primary-600' : 'border-transparent text-gray-500 hover:text-gray-800'"
        :aria-current="activeTab === tab.id ? 'page' : undefined"
        @click="activeTab = tab.id">{{ tab.label }}</button>
    </nav>

    <section v-if="activeTab === 'dashboard'" class="mt-6">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <BaseCard v-for="card in summaryCards" :key="card.label" class="p-4">
          <p class="text-sm text-gray-500">{{ card.label }}</p>
          <p class="mt-2 text-2xl font-semibold text-gray-900">{{ card.value }}</p>
        </BaseCard>
      </div>
      <div class="grid grid-cols-1 gap-5 mt-6 xl:grid-cols-2">
        <BaseCard class="p-5">
          <h3 class="mb-4 text-base font-semibold text-gray-900">Low stock alerts</h3>
          <div v-for="item in dashboard.low_stock || []" :key="item.item_id" class="flex justify-between py-2 text-sm border-b last:border-0">
            <span>{{ item.name }} <small class="text-gray-500">(on hand {{ item.on_hand }}, on order {{ item.on_order }})</small></span><span class="font-semibold">Order {{ item.suggested_order_quantity }}</span>
          </div>
          <p v-if="!(dashboard.low_stock || []).length" class="text-sm text-gray-500">No items below reorder level.</p>
        </BaseCard>
        <BaseCard class="p-5">
          <h3 class="mb-4 text-base font-semibold text-gray-900">Expired / expiring within 90 days</h3>
          <div v-for="batch in dashboard.expiring_batches || []" :key="batch.id" class="flex justify-between py-2 text-sm border-b last:border-0">
            <span>{{ batch.item ? batch.item.name : 'Item' }} · {{ batch.batch_number || 'No batch' }}</span>
            <span class="font-semibold">{{ batch.expiry_date }}</span>
          </div>
          <p v-if="!(dashboard.expiring_batches || []).length" class="text-sm text-gray-500">No batches approaching expiry.</p>
        </BaseCard>
      </div>
    </section>

    <section v-else-if="activeTab === 'products'" class="mt-6">
      <BaseCard class="p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <div><h3 class="text-base font-semibold text-gray-900">Product catalogue</h3>
            <p class="mt-1 text-sm text-gray-500">Manage product details, units, categories, prices and stock tracking in the Crater item catalogue.</p></div>
          <BaseButton @click="$router.push('/admin/items')">Open product catalogue</BaseButton>
        </div>
        <div class="grid grid-cols-1 gap-4 mt-5 sm:grid-cols-3">
          <div class="p-4 rounded bg-gray-50"><p class="text-sm text-gray-500">All products</p><p class="mt-1 text-xl font-semibold">{{ items.length }}</p></div>
          <div class="p-4 rounded bg-gray-50"><p class="text-sm text-gray-500">Stock-tracked</p><p class="mt-1 text-xl font-semibold">{{ trackedItems.length }}</p></div>
          <div class="p-4 rounded bg-gray-50"><p class="text-sm text-gray-500">Not stock-tracked</p><p class="mt-1 text-xl font-semibold">{{ items.length - trackedItems.length }}</p></div>
        </div>
        <div v-if="canManageInventory" class="p-4 mt-5 border rounded">
          <h4 class="mb-3 font-semibold">Inventory settings for a product</h4>
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="saveItemSettings">
            <label class="text-sm xl:col-span-2">Product<select v-model="inventoryItemForm.item_id" required class="w-full mt-1 form-select" @change="selectInventoryItem"><option value="">Select product</option><option v-for="item in items" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
            <label class="flex items-center gap-2 mt-6 text-sm"><input v-model="inventoryItemForm.track_stock" type="checkbox" /> Track stock</label>
            <label class="text-sm">Barcode<input v-model="inventoryItemForm.barcode" class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Reorder point<input v-model.number="inventoryItemForm.reorder_level" type="number" min="0" step="0.001" class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Safety stock<input v-model.number="inventoryItemForm.safety_stock" type="number" min="0" step="0.001" class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Maximum stock<input v-model.number="inventoryItemForm.max_stock_level" type="number" min="0" step="0.001" class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Supplier lead time (days)<input v-model.number="inventoryItemForm.lead_time_days" type="number" min="0" class="w-full mt-1 form-input" /></label>
            <div class="sm:col-span-2 xl:col-span-4"><BaseButton type="submit" :loading="saving" :disabled="!inventoryItemForm.item_id">Save inventory settings</BaseButton></div>
          </form>
        </div>
        <div class="mt-5 overflow-x-auto">
          <table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Product</th><th>Barcode</th><th>Stock tracking</th><th>Reorder level</th></tr></thead>
            <tbody><tr v-for="item in items" :key="item.id" class="border-b last:border-0"><td class="py-2 font-medium">{{ item.name }}</td><td>{{ item.barcode || '—' }}</td><td>{{ item.track_stock ? 'Enabled' : 'Disabled' }}</td><td>{{ item.reorder_level || 0 }}</td></tr>
              <tr v-if="!items.length"><td colspan="4" class="py-3 text-gray-500">No products found.</td></tr></tbody></table>
        </div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'warehouses'" class="mt-6">
      <BaseCard class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Warehouses and stock locations</h3>
        <form v-if="canManageInventory" class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="createWarehouse">
          <label class="text-sm text-gray-600">Store name<input v-model="warehouseForm.name" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Store code<input v-model="warehouseForm.code" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Location<input v-model="warehouseForm.location" class="w-full mt-1 form-input" /></label>
          <label class="flex items-center gap-2 mt-6 text-sm text-gray-700"><input v-model="warehouseForm.is_default" type="checkbox" /> Default dispensing store</label>
          <div class="sm:col-span-2 xl:col-span-4"><BaseButton type="submit" :loading="saving">Add store</BaseButton></div>
        </form>
        <div class="mt-5 overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Store</th><th>Code</th><th>Location</th><th>Default</th><th>Status</th></tr></thead>
          <tbody><tr v-for="warehouse in warehouses" :key="warehouse.id" class="border-b last:border-0"><td class="py-2 font-medium">{{ warehouse.name }}</td><td>{{ warehouse.code }}</td><td>{{ warehouse.location || '—' }}</td><td>{{ warehouse.is_default ? 'Yes' : 'No' }}</td><td>{{ warehouse.is_active ? 'Active' : 'Inactive' }}</td></tr>
            <tr v-if="!warehouses.length"><td colspan="5" class="py-3 text-gray-500">No stores configured.</td></tr></tbody></table></div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'procurement'" class="mt-6 space-y-5">
      <BaseCard v-if="canManageInventory" class="p-5">
        <h3 class="mb-4 font-semibold">Register supplier</h3>
        <form class="grid grid-cols-1 gap-3 sm:grid-cols-3" @submit.prevent="createSupplier">
          <label class="text-sm">Supplier name<input v-model="supplierForm.name" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Contact person<input v-model="supplierForm.contact_person" class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Phone<input v-model="supplierForm.phone" class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Email<input v-model="supplierForm.email" type="email" class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Supplier code<input v-model="supplierForm.code" class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Address<input v-model="supplierForm.address" class="w-full mt-1 form-input" /></label>
          <div class="sm:col-span-3"><BaseButton type="submit" :loading="saving">Save supplier</BaseButton></div>
        </form>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Suppliers</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">Supplier</th><th>Contact</th><th>Phone</th><th>Email</th></tr></thead><tbody>
          <tr v-for="supplier in suppliers" :key="supplier.id" class="border-b"><td class="py-2">{{ supplier.name }}</td><td>{{ supplier.contact_person || '—' }}</td><td>{{ supplier.phone || '—' }}</td><td>{{ supplier.email || '—' }}</td></tr>
          <tr v-if="!suppliers.length"><td colspan="4" class="py-3 text-gray-500">No suppliers registered.</td></tr>
        </tbody></table></div>
      </BaseCard>
      <BaseCard v-if="canManageInventory" class="p-5">
        <h3 class="mb-3 font-semibold">Create purchase order</h3>
        <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="createPurchaseOrder">
          <label class="text-sm">Supplier<select v-model="purchaseOrderForm.supplier_id" required class="w-full mt-1 form-select"><option value="">Select supplier</option><option v-for="supplier in suppliers" :key="supplier.id" :value="supplier.id">{{ supplier.name }}</option></select></label>
          <label class="text-sm">Product<select v-model="purchaseOrderForm.item_id" required class="w-full mt-1 form-select"><option value="">Select product</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
          <label class="text-sm">Quantity<input v-model.number="purchaseOrderForm.quantity_ordered" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Unit cost<input v-model.number="purchaseOrderForm.unit_cost" type="number" min="0" class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Expected delivery<input v-model="purchaseOrderForm.expected_at" type="date" class="w-full mt-1 form-input" /></label>
          <label class="text-sm xl:col-span-3">Notes<input v-model="purchaseOrderForm.notes" class="w-full mt-1 form-input" /></label>
          <div class="sm:col-span-2 xl:col-span-4"><BaseButton type="submit" :loading="saving">Create draft purchase order</BaseButton></div>
        </form>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Purchase orders</h3>
        <div class="space-y-4"><div v-for="order in purchaseOrders" :key="order.id" class="p-3 border rounded">
          <div class="flex flex-wrap items-center justify-between gap-2"><div><strong>{{ order.order_number }}</strong> · {{ order.supplier_name }} <span class="ml-2 text-xs uppercase text-gray-500">{{ order.status }}</span></div>
            <div class="flex gap-2"><button v-if="canManageInventory && order.status === 'draft'" class="text-primary-600" @click="approvePurchaseOrder(order)">Approve</button><button v-if="canManageInventory && ['approved','partially_received'].includes(order.status)" class="text-primary-600" @click="receivePurchaseOrder(order)">Receive</button></div></div>
          <div v-for="line in order.lines" :key="line.id" class="mt-2 text-sm text-gray-600">{{ line.item_name }} — ordered {{ line.quantity_ordered }}, received {{ line.quantity_received }}, unit cost {{ line.unit_cost }}</div>
        </div><p v-if="!purchaseOrders.length" class="text-sm text-gray-500">No purchase orders yet.</p></div>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Goods received notes (GRNs)</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">GRN</th><th>Purchase order</th><th>Warehouse</th><th>Supplier</th><th>Delivery note</th><th>Date</th></tr></thead><tbody>
          <tr v-for="grn in goodsReceipts" :key="grn.id" class="border-b"><td class="py-2">{{ grn.receipt_number }}</td><td>{{ grn.order_number || 'Direct receipt' }}</td><td>{{ grn.warehouse_name }}</td><td>{{ grn.supplier_name || '—' }}</td><td>{{ grn.delivery_note_number || '—' }}</td><td>{{ grn.created_at }}</td></tr>
          <tr v-if="!goodsReceipts.length"><td colspan="6" class="py-3 text-gray-500">No GRNs recorded.</td></tr>
        </tbody></table></div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'requests'" class="mt-6 space-y-5">
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Department stock requisition</h3>
        <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="createRequisition">
          <label class="text-sm">Department / requesting unit<input v-model="requisitionForm.department" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm">Issue-from store<select v-model="requisitionForm.warehouse_id" required class="w-full mt-1 form-select"><option value="">Select store</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
          <label class="text-sm">Product<select v-model="requisitionForm.item_id" required class="w-full mt-1 form-select"><option value="">Select item</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
          <label class="text-sm">Quantity<input v-model.number="requisitionForm.quantity_requested" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm sm:col-span-2 xl:col-span-4">Purpose<input v-model="requisitionForm.purpose" class="w-full mt-1 form-input" /></label>
          <div class="sm:col-span-2 xl:col-span-4"><BaseButton type="submit" :loading="saving">Submit requisition</BaseButton></div>
        </form>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Department requisitions</h3>
        <div class="space-y-4"><div v-for="req in requisitions" :key="req.id" class="p-3 border rounded">
          <div class="flex flex-wrap items-center justify-between gap-2"><div><strong>{{ req.request_number }}</strong> · {{ req.department }} <span class="ml-2 text-xs uppercase text-gray-500">{{ req.status }}</span></div>
            <div class="flex gap-3"><button v-if="canManageInventory && req.status === 'submitted'" class="text-primary-600" @click="approveRequisition(req)">Approve</button><button v-if="canManageInventory && ['approved','partially_fulfilled'].includes(req.status)" class="text-primary-600" @click="fulfillRequisition(req)">Issue outstanding</button></div></div>
          <div v-for="line in req.lines" :key="line.id" class="mt-2 text-sm text-gray-600">{{ line.item_name }} — requested {{ line.quantity_requested }}, issued {{ line.quantity_issued }}</div>
        </div><p v-if="!requisitions.length" class="text-sm text-gray-500">No department requests yet.</p></div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'operations'" class="mt-6 space-y-5">
      <BaseCard v-if="canManageInventory" class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Receive stock</h3>
        <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" @submit.prevent="receiveStock">
          <label class="text-sm text-gray-600 xl:col-span-2">Stock-tracked item<select v-model="receiveForm.item_id" required class="w-full mt-1 form-select"><option value="">Select item</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
          <label class="text-sm text-gray-600 xl:col-span-2">Destination store<select v-model="receiveForm.warehouse_id" required class="w-full mt-1 form-select"><option value="">Select store</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
          <label class="text-sm text-gray-600">Quantity<input v-model.number="receiveForm.quantity" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Unit cost<input v-model.number="receiveForm.unit_cost" type="number" min="0" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Batch / lot number<input v-model="receiveForm.batch_number" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Expiry date<input v-model="receiveForm.expiry_date" type="date" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600 sm:col-span-2">Supplier / source<input v-model="receiveForm.supplier_name" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Delivery note<input v-model="receiveForm.delivery_note_number" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600">Supplier invoice<input v-model="receiveForm.invoice_number" class="w-full mt-1 form-input" /></label>
          <label class="text-sm text-gray-600 sm:col-span-2">Inspection notes<input v-model="receiveForm.inspection_notes" class="w-full mt-1 form-input" /></label>

          <div class="sm:col-span-2 xl:col-span-4"><BaseButton type="submit" :loading="saving">Receive stock</BaseButton></div>
        </form>
      </BaseCard>
      <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
        <BaseCard v-if="canManageInventory" class="p-5">
          <h3 class="mb-4 text-base font-semibold text-gray-900">Stock adjustment / loss / damage</h3>
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2" @submit.prevent="adjustStock">
            <label class="text-sm text-gray-600 sm:col-span-2">Item<select v-model="adjustForm.item_id" required class="w-full mt-1 form-select"><option value="">Select item</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
            <label class="text-sm text-gray-600 sm:col-span-2">Store<select v-model="adjustForm.warehouse_id" required class="w-full mt-1 form-select"><option value="">Select store</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
            <label class="text-sm text-gray-600">Direction<select v-model="adjustForm.direction" class="w-full mt-1 form-select"><option value="IN">Increase stock</option><option value="OUT">Decrease stock</option></select></label>
            <label class="text-sm text-gray-600">Quantity<input v-model.number="adjustForm.quantity" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
            <label class="text-sm text-gray-600 sm:col-span-2">Reason<input v-model="adjustForm.reason" required class="w-full mt-1 form-input" /></label>
            <div class="sm:col-span-2"><BaseButton type="submit" :loading="saving">Save adjustment</BaseButton></div>
          </form>
        </BaseCard>
        <BaseCard v-if="canManageInventory" class="p-5">
          <h3 class="mb-4 text-base font-semibold text-gray-900">Transfer between stores</h3>
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2" @submit.prevent="transferStock">
            <label class="text-sm text-gray-600 sm:col-span-2">Item<select v-model="transferForm.item_id" required class="w-full mt-1 form-select"><option value="">Select item</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
            <label class="text-sm text-gray-600">From store<select v-model="transferForm.from_warehouse_id" required class="w-full mt-1 form-select"><option value="">Select source</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
            <label class="text-sm text-gray-600">To store<select v-model="transferForm.to_warehouse_id" required class="w-full mt-1 form-select"><option value="">Select destination</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
            <label class="text-sm text-gray-600">Quantity<input v-model.number="transferForm.quantity" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
            <label class="text-sm text-gray-600">Notes<input v-model="transferForm.notes" class="w-full mt-1 form-input" /></label>
            <div class="sm:col-span-2"><BaseButton type="submit" :loading="saving">Transfer stock</BaseButton></div>
          </form>
        </BaseCard>
      </div>
        <BaseCard v-if="canManageInventory" class="p-5">
          <h3 class="mb-3 font-semibold">Return stock to store</h3>
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2" @submit.prevent="returnStock">
            <label class="text-sm">Item<select v-model="returnForm.item_id" required class="w-full mt-1 form-select"><option value="">Select item</option><option v-for="item in trackedItems" :key="item.id" :value="item.id">{{ item.name }}</option></select></label>
            <label class="text-sm">Destination store<select v-model="returnForm.warehouse_id" required class="w-full mt-1 form-select"><option value="">Select store</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select></label>
            <label class="text-sm">Quantity<input v-model.number="returnForm.quantity" type="number" min="0.001" step="0.001" required class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Return source<select v-model="returnForm.source" class="w-full mt-1 form-select"><option value="department">Department</option><option value="supplier">Supplier</option></select></label>
            <label class="text-sm">Batch number<input v-model="returnForm.batch_number" class="w-full mt-1 form-input" /></label>
            <label class="text-sm">Expiry date<input v-model="returnForm.expiry_date" type="date" class="w-full mt-1 form-input" /></label>
            <label class="text-sm sm:col-span-2">Reason<input v-model="returnForm.reason" required class="w-full mt-1 form-input" /></label>
            <div class="sm:col-span-2"><BaseButton type="submit" :loading="saving">Record return</BaseButton></div>
          </form>
        </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Completed stock transfers</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">Reference</th><th>Item</th><th>From</th><th>To</th><th>Quantity</th><th>Status</th><th>Date</th><th>Action</th></tr></thead><tbody>
          <tr v-for="transfer in transfers" :key="transfer.id" class="border-b"><td class="py-2">{{ transfer.transfer_number }}</td><td>{{ transfer.item_name }}</td><td>{{ transfer.from_warehouse_name }}</td><td>{{ transfer.to_warehouse_name }}</td><td>{{ transfer.quantity }}</td><td>{{ transfer.status }}</td><td>{{ transfer.created_at }}</td><td><button v-if="canManageInventory && transfer.status === 'dispatched'" class="text-primary-600" @click="receiveTransfer(transfer)">Confirm receipt</button><span v-else>—</span></td></tr>
          <tr v-if="!transfers.length"><td colspan="8" class="py-3 text-gray-500">No transfers recorded.</td></tr>
        </tbody></table></div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'control'" class="mt-6 space-y-5">
      <BaseCard v-if="canManageInventory" class="p-5">
        <div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-semibold">Physical stocktake</h3><p class="text-sm text-gray-500">Create a count session, enter physical counts, review variances and post approved adjustments.</p></div>
          <form class="flex flex-wrap gap-2" @submit.prevent="createStocktake"><select v-model="stocktakeWarehouse" required class="form-select"><option value="">Select store</option><option v-for="warehouse in warehouses" :key="warehouse.id" :value="warehouse.id">{{ warehouse.name }}</option></select><BaseButton type="submit" :loading="saving">Start stocktake</BaseButton></form></div>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Stocktake sessions</h3>
        <div class="space-y-3"><div v-for="session in stocktakes" :key="session.id" class="p-3 border rounded">
          <div class="flex flex-wrap justify-between gap-2"><button class="font-medium text-primary-600" @click="selectedStocktake = session">{{ session.stocktake_number }}</button><span class="text-xs uppercase text-gray-500">{{ session.warehouse_name }} · {{ session.status }}</span></div>
        </div><p v-if="!stocktakes.length" class="text-sm text-gray-500">No stocktake sessions.</p></div>
      </BaseCard>
      <BaseCard v-if="selectedStocktake" class="p-5">
        <div class="flex flex-wrap items-center justify-between gap-3"><h3 class="font-semibold">{{ selectedStocktake.stocktake_number }} — physical count</h3><span class="text-sm text-gray-500">{{ selectedStocktake.status }}</span></div>
        <div class="mt-4 overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">Product</th><th>Expected</th><th>Counted quantity</th><th>Variance</th></tr></thead><tbody>
          <tr v-for="line in selectedStocktake.lines" :key="line.id" class="border-b"><td class="py-2">{{ line.item_name }}</td><td>{{ line.expected_quantity }}</td><td><input v-if="selectedStocktake.status === 'counting'" v-model.number="line.counted_quantity" type="number" min="0" step="0.001" class="w-28 form-input" /><span v-else>{{ line.counted_quantity }}</span></td><td>{{ line.variance }}</td></tr>
        </tbody></table></div>
        <div class="flex gap-2 mt-4"><BaseButton v-if="canManageInventory && selectedStocktake.status === 'counting'" @click="saveStocktakeCounts">Save physical counts</BaseButton><BaseButton v-if="canManageInventory && selectedStocktake.status === 'counted'" @click="postStocktake">Approve and post variances</BaseButton></div>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Batch and expiry control (FEFO)</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Item</th><th>Store</th><th>Batch</th><th>Received</th><th>Expiry</th><th>On hand</th><th>Unit cost</th></tr></thead>
          <tbody><tr v-for="batch in batches" :key="batch.id" class="border-b last:border-0"><td class="py-2 font-medium">{{ batch.item ? batch.item.name : '—' }}</td><td>{{ batch.warehouse ? batch.warehouse.name : '—' }}</td><td>{{ batch.batch_number || '—' }}</td><td>{{ batch.received_at || '—' }}</td><td>{{ batch.expiry_date || '—' }}</td><td>{{ batch.quantity_on_hand }}</td><td>{{ batch.unit_cost }}</td></tr>
            <tr v-if="!batches.length"><td colspan="7" class="py-3 text-gray-500">No stock batches recorded.</td></tr></tbody></table></div>
      </BaseCard>
    </section>
    <section v-else-if="activeTab === 'reports'" class="mt-6">
      <div class="grid grid-cols-1 gap-5 xl:grid-cols-2">
        <BaseCard class="p-5">
          <h3 class="mb-3 font-semibold">Inventory valuation by item and store</h3>
          <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">Item</th><th>Store</th><th>Quantity</th><th>Value</th></tr></thead><tbody>
            <tr v-for="row in reportData.stock_valuation || []" :key="row.item_id + '-' + row.warehouse_id" class="border-b"><td class="py-2">{{ row.item?.name || '—' }}</td><td>{{ row.warehouse?.name || '—' }}</td><td>{{ row.quantity_on_hand }}</td><td>{{ row.stock_value }}</td></tr>
            <tr v-if="!(reportData.stock_valuation || []).length"><td colspan="4" class="py-3 text-gray-500">No valuation data.</td></tr>
          </tbody></table></div>
        </BaseCard>
        <BaseCard class="p-5">
          <h3 class="mb-3 font-semibold">Department consumption</h3>
          <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="border-b text-gray-500"><th class="py-2">Department</th><th>Item</th><th>Quantity issued</th></tr></thead><tbody>
            <tr v-for="row in reportData.department_consumption || []" :key="row.department + row.item_name" class="border-b"><td class="py-2">{{ row.department || '—' }}</td><td>{{ row.item_name }}</td><td>{{ row.quantity_issued }}</td></tr>
            <tr v-if="!(reportData.department_consumption || []).length"><td colspan="3" class="py-3 text-gray-500">No department issues recorded.</td></tr>
          </tbody></table></div>
        </BaseCard>
      </div>
      <BaseCard class="p-5">
        <h3 class="mb-3 font-semibold">Movement summary</h3>
        <div class="flex flex-wrap gap-3"><div v-for="row in reportData.movement_summary || []" :key="row.type + row.direction" class="p-3 rounded bg-gray-50"><p class="text-xs text-gray-500">{{ row.type }} · {{ row.direction }}</p><p class="font-semibold">{{ row.quantity }} <span class="text-xs font-normal text-gray-500">({{ row.transactions }} transactions)</span></p></div></div>
      </BaseCard>
      <BaseCard class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Stock movement ledger</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Date</th><th>Item</th><th>Store</th><th>Movement</th><th>Direction</th><th>Quantity</th><th>Reference / notes</th><th>Recorded by</th></tr></thead>
          <tbody><tr v-for="movement in movements" :key="movement.id" class="border-b last:border-0"><td class="py-2">{{ movement.created_at }}</td><td>{{ movement.item ? movement.item.name : '—' }}</td><td>{{ movement.warehouse ? movement.warehouse.name : '—' }}</td><td>{{ movement.type }}</td><td>{{ movement.direction }}</td><td>{{ movement.quantity }}</td><td>{{ movement.notes || movement.reference_id || '—' }}</td><td>{{ movement.creator?.name || '—' }}</td></tr>
            <tr v-if="!movements.length"><td colspan="8" class="py-3 text-gray-500">No movements recorded.</td></tr></tbody></table></div>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'settings'" class="mt-6">
      <BaseCard class="p-5">
        <h3 class="text-base font-semibold text-gray-900">Inventory configuration</h3>
        <p class="mt-1 text-sm text-gray-500">Access is controlled by Crater inventory permissions. Stock tracking and reorder levels are configured on each product.</p>
        <div class="mt-4 flex flex-wrap gap-3"><BaseButton variant="primary-outline" @click="$router.push('/admin/items')">Configure products</BaseButton><BaseButton variant="primary-outline" @click="activeTab = 'warehouses'">Manage warehouses</BaseButton></div>
      </BaseCard>
    </section>
  </BasePage>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import { useUserStore } from '@/scripts/admin/stores/user'

const userStore = useUserStore()
const canManageInventory = computed(() => userStore.hasAbilities('manage-inventory'))

const dashboard = ref({})
const warehouses = ref([])
const items = ref([])
const batches = ref([])
const movements = ref([])
const transfers = ref([])
const suppliers = ref([])
const purchaseOrders = ref([])
const goodsReceipts = ref([])
const requisitions = ref([])
const stocktakes = ref([])
const reportData = ref({ stock_valuation: [], department_consumption: [], movement_summary: [] })
const selectedStocktake = ref(null)
const stocktakeWarehouse = ref('')
const saving = ref(false)
const loading = ref(false)
const activeTab = ref('dashboard')
const tabs = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'products', label: 'Products' },
  { id: 'warehouses', label: 'Warehouses' },
  { id: 'procurement', label: 'Procurement' },
  { id: 'requests', label: 'Department Requests' },
  { id: 'operations', label: 'Stock Operations' },
  { id: 'control', label: 'Stock Control' },
  { id: 'reports', label: 'Reports' },
  { id: 'settings', label: 'Settings' },
]
const message = ref('')

const warehouseForm = reactive({ name: '', code: '', location: '', is_default: false })
const receiveForm = reactive({ item_id: '', warehouse_id: '', quantity: 1, unit_cost: 0, batch_number: '', expiry_date: '', supplier_name: '', delivery_note_number: '', invoice_number: '', inspection_notes: '' })
const adjustForm = reactive({ item_id: '', warehouse_id: '', direction: 'IN', quantity: 1, reason: '' })
const transferForm = reactive({ item_id: '', from_warehouse_id: '', to_warehouse_id: '', quantity: 1, notes: '' })
const supplierForm = reactive({ name: '', code: '', contact_person: '', phone: '', email: '', address: '' })
const purchaseOrderForm = reactive({ supplier_id: '', item_id: '', quantity_ordered: 1, unit_cost: 0, expected_at: '', notes: '' })
const requisitionForm = reactive({ warehouse_id: '', department: '', item_id: '', quantity_requested: 1, purpose: '' })
const returnForm = reactive({ item_id: '', warehouse_id: '', quantity: 1, source: 'department', batch_number: '', expiry_date: '', reason: '' })
const inventoryItemForm = reactive({ item_id: '', track_stock: false, barcode: '', reorder_level: 0, safety_stock: 0, max_stock_level: 0, lead_time_days: 0 })

const trackedItems = computed(() => items.value.filter((item) => item.track_stock))
const summaryCards = computed(() => [
  { label: 'Tracked items', value: dashboard.value.tracked_items || 0 },
  { label: 'Active stores', value: dashboard.value.warehouse_count || 0 },
  { label: 'Stock batches', value: dashboard.value.batch_count || 0 },
  { label: 'Units on hand', value: dashboard.value.stock_units || 0 },
  { label: 'Stock value (company currency)', value: dashboard.value.stock_value || 0 },
  { label: 'Pending requisitions', value: dashboard.value.pending_requisitions || 0 },
  { label: 'Open purchase orders', value: dashboard.value.pending_purchase_orders || 0 },
  { label: 'Transfers in transit', value: dashboard.value.in_transit_transfers || 0 },
])

function printInventoryDocument(title, sections) {
  const escapeHtml = (value) => String(value === null || value === undefined || value === '' ? '—' : value)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#039;')
  const printableSections = sections.filter((section) => section.rows && section.rows.length)
  if (!printableSections.length) {
    message.value = 'There is no data in this section to print.'
    return
  }
  const content = printableSections.map((section) => {
    const columns = section.columns || Object.keys(section.rows[0])
    const heading = '<thead><tr>' + columns.map((column) => '<th>' + escapeHtml(section.labels?.[column] || column.replace(/_/g, ' ')) + '</th>').join('') + '</tr></thead>'
    const body = '<tbody>' + section.rows.map((row) => '<tr>' + columns.map((column) => {
      const value = row[column]
      const display = value && typeof value === 'object' ? (value.name || value.label || JSON.stringify(value)) : value
      return '<td>' + escapeHtml(display) + '</td>'
    }).join('') + '</tr>').join('') + '</tbody>'
    return '<section><h2>' + escapeHtml(section.title) + '</h2><table>' + heading + body + '</table></section>'
  }).join('')
  const popup = window.open('', '_blank', 'width=1100,height=800')
  if (!popup) {
    message.value = 'Allow pop-ups for this site to print inventory reports.'
    return
  }
  popup.document.open()
  popup.document.write('<!doctype html><html><head><title>' + escapeHtml(title) + '</title><meta charset="utf-8"><style>' +
    'body{font:12px Arial,sans-serif;color:#111;padding:24px}h1{font-size:22px;margin:0 0 6px}h2{font-size:15px;margin:22px 0 8px}p.meta{color:#555;margin:0 0 18px}' +
    'table{width:100%;border-collapse:collapse;margin-bottom:18px}th,td{border:1px solid #bbb;padding:6px;text-align:left;vertical-align:top}th{background:#eee;text-transform:capitalize}' +
    'tr{page-break-inside:avoid}section{page-break-inside:auto}.signatures{display:flex;gap:60px;margin-top:45px}.signatures span{width:30%;border-top:1px solid #555;padding-top:6px}' +
    '@media print{body{padding:0}@page{size:auto;margin:14mm}}</style></head><body><h1>ClinicHIS — ' + escapeHtml(title) +
    '</h1><p class="meta">Generated: ' + escapeHtml(new Date().toLocaleString()) + ' · Company inventory report</p>' + content +
    '<div class="signatures"><span>Prepared by / Signature</span><span>Checked by / Signature</span><span>Approved by / Signature</span></div></body></html>')
  popup.document.close()
  popup.focus()
  window.setTimeout(() => popup.print(), 350)
}

function movementPrintRows() {
  return movements.value.map((row) => ({
    date: row.created_at, item: row.item?.name, store: row.warehouse?.name,
    movement: row.type, direction: row.direction, quantity: row.quantity,
    batch: row.batch?.batch_number, reference: row.reference_id || row.notes,
    recorded_by: row.creator?.name,
  }))
}

function batchPrintRows() {
  return batches.value.map((row) => ({
    item: row.item?.name, store: row.warehouse?.name, batch: row.batch_number,
    received: row.quantity_received, on_hand: row.quantity_on_hand,
    unit_cost: row.unit_cost, received_at: row.received_at, expiry_date: row.expiry_date,
    supplier: row.supplier_name, reference: row.reference,
  }))
}

function purchaseOrderPrintRows() {
  return purchaseOrders.value.map((row) => ({
    order_number: row.order_number, supplier: row.supplier_name, status: row.status,
    expected_at: row.expected_at, created_at: row.created_at, notes: row.notes,
  }))
}

function purchaseOrderLinePrintRows() {
  return purchaseOrders.value.flatMap((order) => (order.lines || []).map((line) => ({
    order_number: order.order_number, supplier: order.supplier_name, item: line.item_name,
    quantity_ordered: line.quantity_ordered, quantity_received: line.quantity_received,
    unit_cost: line.unit_cost,
  })))
}

function goodsReceiptPrintRows() {
  return goodsReceipts.value.map((row) => ({
    receipt_number: row.receipt_number, purchase_order: row.order_number || 'Direct receipt',
    warehouse: row.warehouse_name, supplier: row.supplier_name,
    delivery_note: row.delivery_note_number, invoice: row.invoice_number,
    status: row.status, date: row.created_at,
  }))
}

function goodsReceiptLinePrintRows() {
  return goodsReceipts.value.flatMap((receipt) => (receipt.lines || []).map((line) => ({
    receipt_number: receipt.receipt_number, item: line.item_name,
    batch: line.batch_number, expiry_date: line.expiry_date,
    delivered: line.quantity_delivered, accepted: line.quantity_accepted,
    rejected: line.quantity_rejected, unit_cost: line.unit_cost,
  })))
}

function requisitionPrintRows() {
  return requisitions.value.map((row) => ({
    request_number: row.request_number, department: row.department,
    status: row.status, purpose: row.purpose, requested_by: row.requested_by,
    created_at: row.created_at,
  }))
}

function requisitionLinePrintRows() {
  return requisitions.value.flatMap((request) => (request.lines || []).map((line) => ({
    request_number: request.request_number, department: request.department,
    item: line.item_name, requested: line.quantity_requested, issued: line.quantity_issued,
  })))
}

function transferPrintRows() {
  return transfers.value.map((row) => ({
    transfer_number: row.transfer_number, item: row.item_name,
    from_store: row.from_warehouse_name, to_store: row.to_warehouse_name,
    quantity: row.quantity, status: row.status, dispatched_at: row.dispatched_at,
    received_at: row.received_at, notes: row.notes,
  }))
}

function stocktakePrintRows() {
  return stocktakes.value.map((row) => ({
    stocktake_number: row.stocktake_number, warehouse: row.warehouse_name,
    status: row.status, notes: row.notes, created_at: row.created_at,
    posted_at: row.posted_at,
  }))
}

function stocktakeLinePrintRows() {
  return stocktakes.value.flatMap((stocktake) => (stocktake.lines || []).map((line) => ({
    stocktake_number: stocktake.stocktake_number, warehouse: stocktake.warehouse_name,
    item: line.item_name, expected: line.expected_quantity,
    counted: line.counted_quantity, variance: line.variance,
  })))
}

function reportPrintSections() {
  return [
    { title: 'Stock valuation', rows: (reportData.value.stock_valuation || []).map((row) => ({
      item: row.item?.name, store: row.warehouse?.name, quantity_on_hand: row.quantity_on_hand, stock_value: row.stock_value,
    })) },
    { title: 'Department consumption', rows: reportData.value.department_consumption || [] },
    { title: 'Movement summary', rows: reportData.value.movement_summary || [] },
    { title: 'Low stock and reorder recommendations', rows: dashboard.value.low_stock || [] },
    { title: 'Expired and expiring batches', rows: (dashboard.value.expiring_batches || []).map((row) => ({
      item: row.item?.name, batch: row.batch_number, expiry_date: row.expiry_date, quantity_on_hand: row.quantity_on_hand,
    })) },
    { title: 'Stock movement ledger', rows: movementPrintRows() },
  ]
}

function printActiveSection() {
  const sections = {
    dashboard: [
      { title: 'Inventory summary', rows: summaryCards.value.map((row) => ({ metric: row.label, value: row.value })) },
      { title: 'Low stock alerts', rows: dashboard.value.low_stock || [] },
      { title: 'Expiring batches', rows: (dashboard.value.expiring_batches || []).map((row) => ({ item: row.item?.name, batch: row.batch_number, expiry_date: row.expiry_date })) },
    ],
    products: [{ title: 'Product catalogue', rows: items.value.map((row) => ({ name: row.name, barcode: row.barcode, track_stock: row.track_stock ? 'Yes' : 'No', reorder_level: row.reorder_level })) }],
    warehouses: [{ title: 'Warehouses and stock locations', rows: warehouses.value }],
    procurement: [
      { title: 'Suppliers', rows: suppliers.value },
      { title: 'Purchase orders', rows: purchaseOrderPrintRows() },
      { title: 'Purchase order lines', rows: purchaseOrderLinePrintRows() },
      { title: 'Goods received notes', rows: goodsReceiptPrintRows() },
      { title: 'Goods received lines', rows: goodsReceiptLinePrintRows() },
    ],
    requests: [
      { title: 'Department requisitions', rows: requisitionPrintRows() },
      { title: 'Requisition lines', rows: requisitionLinePrintRows() },
    ],
    operations: [
      { title: 'Stock movement transactions (receipts, issues, adjustments, transfers and returns)', rows: movementPrintRows() },
      { title: 'Inter-store transfers', rows: transferPrintRows() },
      { title: 'Current stock batches', rows: batchPrintRows() },
    ],
    control: [
      { title: 'Batch and expiry balances', rows: batchPrintRows() },
      { title: 'Stocktake sessions', rows: stocktakePrintRows() },
      { title: 'Stocktake counts and variances', rows: stocktakeLinePrintRows() },
    ],
    reports: reportPrintSections(),
    settings: [
      { title: 'Warehouses', rows: warehouses.value },
      { title: 'Product stock settings', rows: items.value.map((row) => ({ name: row.name, track_stock: row.track_stock, barcode: row.barcode, reorder_level: row.reorder_level, safety_stock: row.safety_stock, max_stock_level: row.max_stock_level, lead_time_days: row.lead_time_days })) },
    ],
  }
  printInventoryDocument(tabs.find((tab) => tab.id === activeTab.value)?.label || 'Inventory', sections[activeTab.value] || [])
}

function printAllTransactions() {
  printInventoryDocument('All Inventory Transactions and Summary', [
    { title: 'Inventory summary', rows: summaryCards.value.map((row) => ({ metric: row.label, value: row.value })) },
    { title: 'Stock movement ledger — all transaction types', rows: movementPrintRows() },
    { title: 'Purchase orders', rows: purchaseOrderPrintRows() },
    { title: 'Purchase order lines', rows: purchaseOrderLinePrintRows() },
    { title: 'Goods received notes', rows: goodsReceiptPrintRows() },
    { title: 'Goods received lines', rows: goodsReceiptLinePrintRows() },
    { title: 'Department requisitions', rows: requisitionPrintRows() },
    { title: 'Requisition lines', rows: requisitionLinePrintRows() },
    { title: 'Inter-store transfers', rows: transferPrintRows() },
    { title: 'Stocktake sessions', rows: stocktakePrintRows() },
    { title: 'Stocktake counts and variances', rows: stocktakeLinePrintRows() },
    { title: 'Current batch balances and expiry', rows: batchPrintRows() },
    ...reportPrintSections(),
  ])
}

onMounted(loadData)

async function loadData() {
  loading.value = true
  try {
  const [summary, storeResponse, itemResponse, batchResponse, movementResponse, supplierResponse, orderResponse, grnResponse, requisitionResponse, stocktakeResponse, reportResponse, transferResponse] = await Promise.all([
    axios.get('/api/v1/inventory/dashboard'),
    axios.get('/api/v1/inventory/warehouses'),
    axios.get('/api/v1/items', { params: { limit: 'all' } }),
    axios.get('/api/v1/inventory/batches', { params: { all: true } }),
    axios.get('/api/v1/inventory/movements', { params: { all: true } }),
    axios.get('/api/v1/inventory/suppliers'),
    axios.get('/api/v1/inventory/purchase-orders', { params: { all: true } }),
    axios.get('/api/v1/inventory/goods-receipts', { params: { all: true } }),
    axios.get('/api/v1/inventory/requisitions', { params: { all: true } }),
    axios.get('/api/v1/inventory/stocktakes', { params: { all: true } }),
    axios.get('/api/v1/inventory/reports'),
    axios.get('/api/v1/inventory/transfers', { params: { all: true } }),
  ])
  dashboard.value = summary.data
  warehouses.value = storeResponse.data.data
  items.value = itemResponse.data.data
  batches.value = batchResponse.data.data
  movements.value = movementResponse.data.data
  suppliers.value = supplierResponse.data.data
  purchaseOrders.value = orderResponse.data.data
  goodsReceipts.value = grnResponse.data.data
  requisitions.value = requisitionResponse.data.data
  stocktakes.value = stocktakeResponse.data.data
  reportData.value = reportResponse.data
  transfers.value = transferResponse.data.data
  if (selectedStocktake.value) selectedStocktake.value = stocktakes.value.find((row) => row.id === selectedStocktake.value.id) || selectedStocktake.value
  } finally {
    loading.value = false
  }
}

async function submitRequest(url, payload, successMessage, method = 'post') {
  saving.value = true
  message.value = ''
  try {
    await axios({ method, url, data: payload })
    message.value = successMessage
    await loadData()
    return true
  } catch (error) {
    message.value = error.response?.data?.message || 'The inventory operation failed.'
    return false
  } finally {
    saving.value = false
  }
}

async function createWarehouse() {
  if (await submitRequest('/api/v1/inventory/warehouses', warehouseForm, 'Store created.')) {
    Object.assign(warehouseForm, { name: '', code: '', location: '', is_default: false })
  }
}

async function receiveStock() {
  const payload = { ...receiveForm }
  if (await submitRequest('/api/v1/inventory/receive', payload, 'Stock received and GRN recorded.')) {
    Object.assign(receiveForm, { item_id: '', warehouse_id: '', quantity: 1, unit_cost: 0, batch_number: '', expiry_date: '', supplier_name: '', delivery_note_number: '', invoice_number: '', inspection_notes: '' })
  }
}

async function adjustStock() {
  await submitRequest('/api/v1/inventory/adjust', adjustForm, 'Stock adjustment saved.')
}

async function transferStock() {
  await submitRequest('/api/v1/inventory/transfer', transferForm, 'Stock transfer completed.')
}

function selectInventoryItem() {
  const item = items.value.find((row) => Number(row.id) === Number(inventoryItemForm.item_id))
  if (!item) return
  Object.assign(inventoryItemForm, {
    track_stock: !!item.track_stock, barcode: item.barcode || '',
    reorder_level: Number(item.reorder_level || 0), safety_stock: Number(item.safety_stock || 0),
    max_stock_level: Number(item.max_stock_level || 0), lead_time_days: Number(item.lead_time_days || 0),
  })
}

async function saveItemSettings() {
  if (!inventoryItemForm.item_id) return
  if (await submitRequest('/api/v1/inventory/items/' + inventoryItemForm.item_id + '/settings', {
    track_stock: inventoryItemForm.track_stock, barcode: inventoryItemForm.barcode,
    reorder_level: inventoryItemForm.reorder_level, safety_stock: inventoryItemForm.safety_stock,
    max_stock_level: inventoryItemForm.max_stock_level, lead_time_days: inventoryItemForm.lead_time_days,
  }, 'Inventory product settings updated.', 'put')) selectInventoryItem()
}

async function createSupplier() {
  if (await submitRequest('/api/v1/inventory/suppliers', supplierForm, 'Supplier saved.')) Object.assign(supplierForm, { name: '', code: '', contact_person: '', phone: '', email: '', address: '' })
}

async function createPurchaseOrder() {
  const payload = { supplier_id: purchaseOrderForm.supplier_id, expected_at: purchaseOrderForm.expected_at || null, notes: purchaseOrderForm.notes, lines: [{ item_id: purchaseOrderForm.item_id, quantity_ordered: purchaseOrderForm.quantity_ordered, unit_cost: purchaseOrderForm.unit_cost }] }
  if (await submitRequest('/api/v1/inventory/purchase-orders', payload, 'Draft purchase order created.')) Object.assign(purchaseOrderForm, { supplier_id: '', item_id: '', quantity_ordered: 1, unit_cost: 0, expected_at: '', notes: '' })
}

async function approvePurchaseOrder(order) {
  if (await submitRequest('/api/v1/inventory/purchase-orders/' + order.id + '/approve', {}, 'Purchase order approved.')) await loadData()
}

async function receivePurchaseOrder(order) {
  const warehouseId = warehouses.value.find((w) => w.is_default)?.id || warehouses.value[0]?.id
  if (!warehouseId || !order.lines?.length) { message.value = 'Configure a warehouse and purchase order lines first.'; return }
  const line = order.lines.find((row) => Number(row.quantity_received) < Number(row.quantity_ordered))
  if (!line) return
  const remaining = Number(line.quantity_ordered) - Number(line.quantity_received)
  const quantity = Number(window.prompt('Quantity delivered for ' + line.item_name + ' (outstanding ' + remaining + ')', remaining))
  if (!quantity || quantity <= 0) return
  const accepted = Number(window.prompt('Accepted quantity after inspection', quantity))
  if (Number.isNaN(accepted) || accepted < 0 || accepted > quantity) return
  const batchNumber = window.prompt('Batch / lot number (optional)', '') || null
  const expiryDate = window.prompt('Expiry date YYYY-MM-DD (optional)', '') || null
  const deliveryNote = window.prompt('Supplier delivery note number (optional)', '') || null
  const supplierInvoice = window.prompt('Supplier invoice number (optional)', '') || null
  await submitRequest('/api/v1/inventory/purchase-orders/' + order.id + '/receive', {
    warehouse_id: warehouseId, delivery_note_number: deliveryNote, invoice_number: supplierInvoice,
    lines: [{ line_id: line.id, quantity, accepted_quantity: accepted, batch_number: batchNumber, expiry_date: expiryDate }],
  }, 'Goods received, inspected and GRN created.')
}

async function createRequisition() {
  const payload = { warehouse_id: requisitionForm.warehouse_id, department: requisitionForm.department, purpose: requisitionForm.purpose, lines: [{ item_id: requisitionForm.item_id, quantity_requested: requisitionForm.quantity_requested }] }
  if (await submitRequest('/api/v1/inventory/requisitions', payload, 'Department requisition submitted.')) Object.assign(requisitionForm, { warehouse_id: '', department: '', item_id: '', quantity_requested: 1, purpose: '' })
}

async function approveRequisition(req) {
  await submitRequest('/api/v1/inventory/requisitions/' + req.id + '/approve', {}, 'Requisition approved.')
}

async function fulfillRequisition(req) {
  const lines = req.lines.filter((line) => Number(line.quantity_issued) < Number(line.quantity_requested)).map((line) => ({ line_id: line.id, quantity: Number(line.quantity_requested) - Number(line.quantity_issued) }))
  if (lines.length && await submitRequest('/api/v1/inventory/requisitions/' + req.id + '/fulfill', { lines }, 'Approved stock issued to department.')) await loadData()
}

async function receiveTransfer(transfer) {
  await submitRequest('/api/v1/inventory/transfers/' + transfer.id + '/receive', {}, 'Transfer receipt confirmed at destination.')
}

async function returnStock() {
  if (await submitRequest('/api/v1/inventory/returns', returnForm, 'Stock return recorded.')) Object.assign(returnForm, { item_id: '', warehouse_id: '', quantity: 1, source: 'department', batch_number: '', expiry_date: '', reason: '' })
}

async function createStocktake() {
  if (await submitRequest('/api/v1/inventory/stocktakes', { warehouse_id: stocktakeWarehouse.value }, 'Stocktake session created.')) stocktakeWarehouse.value = ''
}

async function saveStocktakeCounts() {
  const lines = selectedStocktake.value.lines.filter((line) => line.counted_quantity !== null && line.counted_quantity !== '').map((line) => ({ line_id: line.id, counted_quantity: Number(line.counted_quantity) }))
  if (lines.length !== selectedStocktake.value.lines.length) { message.value = 'Enter a physical count for every line before saving.'; return }
  if (await submitRequest('/api/v1/inventory/stocktakes/' + selectedStocktake.value.id + '/counts', { lines }, 'Physical counts saved.')) await loadData()
}

async function postStocktake() {
  if (await submitRequest('/api/v1/inventory/stocktakes/' + selectedStocktake.value.id + '/post', {}, 'Stocktake variances posted to the stock ledger.')) await loadData()
}
</script>

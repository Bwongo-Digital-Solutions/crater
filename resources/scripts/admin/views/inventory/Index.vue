<template>
  <BasePage>
    <BasePageHeader title="Inventory">
      <BaseBreadcrumb>
        <BaseBreadcrumbItem title="Home" to="dashboard" />
        <BaseBreadcrumbItem title="Inventory" to="#" active />
      </BaseBreadcrumb>
      <template #actions>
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
            <span>{{ item.name }}</span><span class="font-semibold">{{ item.on_hand }} / {{ item.reorder_level }}</span>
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
        <div class="mt-5 overflow-x-auto">
          <table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Product</th><th>SKU</th><th>Stock tracking</th><th>Reorder level</th></tr></thead>
            <tbody><tr v-for="item in items" :key="item.id" class="border-b last:border-0"><td class="py-2 font-medium">{{ item.name }}</td><td>{{ item.sku || '—' }}</td><td>{{ item.track_stock ? 'Enabled' : 'Disabled' }}</td><td>{{ item.reorder_level || 0 }}</td></tr>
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

    <section v-else-if="activeTab === 'procurement'" class="mt-6">
      <BaseCard class="p-5">
        <h3 class="text-base font-semibold text-gray-900">Procurement and receiving</h3>
        <p class="mt-1 text-sm text-gray-500">Purchase requisitions, supplier purchase orders, delivery matching, inspection and Goods Received Notes.</p>
        <div class="grid grid-cols-1 gap-4 mt-5 sm:grid-cols-3">
          <div class="p-4 border rounded"><p class="font-medium">Suppliers</p><p class="mt-1 text-sm text-gray-500">Supplier records and purchasing contacts.</p></div>
          <div class="p-4 border rounded"><p class="font-medium">Purchase orders</p><p class="mt-1 text-sm text-gray-500">Order quantities, prices and delivery status.</p></div>
          <div class="p-4 border rounded"><p class="font-medium">Goods received notes</p><p class="mt-1 text-sm text-gray-500">Receive accepted quantities against deliveries.</p></div>
        </div>
        <p class="mt-4 text-sm text-amber-700">Procurement workflow screens and transactional endpoints are the next backend implementation stage; the existing direct receiving workflow remains available under Stock Operations.</p>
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
    </section>

    <section v-else-if="activeTab === 'control'" class="mt-6">
      <BaseCard class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Batch and expiry control (FEFO)</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Item</th><th>Store</th><th>Batch</th><th>Received</th><th>Expiry</th><th>On hand</th><th>Unit cost</th></tr></thead>
          <tbody><tr v-for="batch in batches" :key="batch.id" class="border-b last:border-0"><td class="py-2 font-medium">{{ batch.item ? batch.item.name : '—' }}</td><td>{{ batch.warehouse ? batch.warehouse.name : '—' }}</td><td>{{ batch.batch_number || '—' }}</td><td>{{ batch.received_at || '—' }}</td><td>{{ batch.expiry_date || '—' }}</td><td>{{ batch.quantity_on_hand }}</td><td>{{ batch.unit_cost }}</td></tr>
            <tr v-if="!batches.length"><td colspan="7" class="py-3 text-gray-500">No stock batches recorded.</td></tr></tbody></table></div>
        <p class="mt-4 text-sm text-gray-500">Issue allocation currently uses earliest expiry first and excludes expired batches. Stocktake sessions and approved variance posting are part of the next workflow stage.</p>
      </BaseCard>
    </section>

    <section v-else-if="activeTab === 'reports'" class="mt-6">
      <BaseCard class="p-5">
        <h3 class="mb-4 text-base font-semibold text-gray-900">Stock movement ledger</h3>
        <div class="overflow-x-auto"><table class="w-full text-sm text-left"><thead><tr class="text-gray-500 border-b"><th class="py-2">Date</th><th>Item</th><th>Store</th><th>Movement</th><th>Direction</th><th>Quantity</th><th>Reference / notes</th></tr></thead>
          <tbody><tr v-for="movement in movements" :key="movement.id" class="border-b last:border-0"><td class="py-2">{{ movement.created_at }}</td><td>{{ movement.item ? movement.item.name : '—' }}</td><td>{{ movement.warehouse ? movement.warehouse.name : '—' }}</td><td>{{ movement.type }}</td><td>{{ movement.direction }}</td><td>{{ movement.quantity }}</td><td>{{ movement.notes || movement.reference_id || '—' }}</td></tr>
            <tr v-if="!movements.length"><td colspan="7" class="py-3 text-gray-500">No movements recorded.</td></tr></tbody></table></div>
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
const saving = ref(false)
const loading = ref(false)
const activeTab = ref('dashboard')
const tabs = [
  { id: 'dashboard', label: 'Dashboard' },
  { id: 'products', label: 'Products' },
  { id: 'warehouses', label: 'Warehouses' },
  { id: 'procurement', label: 'Procurement' },
  { id: 'operations', label: 'Stock Operations' },
  { id: 'control', label: 'Stock Control' },
  { id: 'reports', label: 'Reports' },
  { id: 'settings', label: 'Settings' },
]
const message = ref('')

const warehouseForm = reactive({ name: '', code: '', location: '', is_default: false })
const receiveForm = reactive({ item_id: '', warehouse_id: '', quantity: 1, unit_cost: 0, batch_number: '', expiry_date: '', supplier_name: '' })
const adjustForm = reactive({ item_id: '', warehouse_id: '', direction: 'IN', quantity: 1, reason: '' })
const transferForm = reactive({ item_id: '', from_warehouse_id: '', to_warehouse_id: '', quantity: 1, notes: '' })

const trackedItems = computed(() => items.value.filter((item) => item.track_stock))
const summaryCards = computed(() => [
  { label: 'Tracked items', value: dashboard.value.tracked_items || 0 },
  { label: 'Active stores', value: dashboard.value.warehouse_count || 0 },
  { label: 'Stock batches', value: dashboard.value.batch_count || 0 },
  { label: 'Units on hand', value: dashboard.value.stock_units || 0 },
  { label: 'Stock value (company currency)', value: dashboard.value.stock_value || 0 },
])

onMounted(loadData)

async function loadData() {
  loading.value = true
  try {
  const [summary, storeResponse, itemResponse, batchResponse, movementResponse] = await Promise.all([
    axios.get('/api/v1/inventory/dashboard'),
    axios.get('/api/v1/inventory/warehouses'),
    axios.get('/api/v1/items', { params: { limit: 'all' } }),
    axios.get('/api/v1/inventory/batches'),
    axios.get('/api/v1/inventory/movements'),
  ])
  dashboard.value = summary.data
  warehouses.value = storeResponse.data.data
  items.value = itemResponse.data.data
  batches.value = batchResponse.data.data
  movements.value = movementResponse.data.data
  } finally {
    loading.value = false
  }
}

async function submitRequest(url, payload, successMessage) {
  saving.value = true
  message.value = ''
  try {
    await axios.post(url, payload)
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
  if (await submitRequest('/api/v1/inventory/receive', receiveForm, 'Stock received successfully.')) {
    Object.assign(receiveForm, { item_id: '', warehouse_id: '', quantity: 1, unit_cost: 0, batch_number: '', expiry_date: '', supplier_name: '' })
  }
}

async function adjustStock() {
  await submitRequest('/api/v1/inventory/adjust', adjustForm, 'Stock adjustment saved.')
}

async function transferStock() {
  await submitRequest('/api/v1/inventory/transfer', transferForm, 'Stock transfer completed.')
}
</script>

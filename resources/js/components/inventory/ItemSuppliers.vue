<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import { Button } from '@/components/ui/button';
import { sendJson } from '@/lib/api';
import { ExternalLink, Pencil, Plus, Star, Trash2 } from 'lucide-vue-next';
import type { SupplierLink } from '@/types/suppliers';
import { reactive, ref } from 'vue';


const props = defineProps<{ itemUuid: string; links: SupplierLink[]; suppliers: { id: number; name: string }[]; canManage: boolean }>();

const list = ref<SupplierLink[]>([...props.links]);
const editingId = ref<number | 'new' | null>(null);
const saving = ref(false);
const error = ref<string | null>(null);
const empty = () => ({ supplier_id: null as number | null, supplier_part_number: '', product_url: '', moq: '', lead_time_days: '', is_preferred: false, version: 0 });
const form = reactive(empty());
const field = 'h-9 w-full rounded-md border border-input bg-background px-2 text-sm';

function start(link: SupplierLink | null) {
    error.value = null;
    Object.assign(form, empty());
    if (link) {
        Object.assign(form, {
            supplier_id: link.supplier_id,
            supplier_part_number: link.supplier_part_number ?? '',
            product_url: link.product_url ?? '',
            moq: link.moq ?? '',
            lead_time_days: link.lead_time_days === null ? '' : String(link.lead_time_days),
            is_preferred: link.is_preferred,
            version: link.version,
        });
    }
    editingId.value = link ? link.id : 'new';
}

async function save() {
    saving.value = true;
    error.value = null;
    const body = { ...form, lead_time_days: form.lead_time_days === '' ? null : Number(form.lead_time_days), moq: form.moq === '' ? null : form.moq };
    try {
        const res =
            editingId.value === 'new'
                ? await sendJson<{ suppliers: SupplierLink[] }>('POST', route('inventory.items.suppliers.store', props.itemUuid), body)
                : await sendJson<{ suppliers: SupplierLink[] }>('PUT', route('inventory.item-suppliers.update', editingId.value as number), body);
        list.value = res.suppliers;
        editingId.value = null;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        saving.value = false;
    }
}

async function remove(link: SupplierLink) {
    if (!confirm(`Remove ${link.name} ${link.supplier_part_number ?? ''} from this item?`)) return;
    error.value = null;
    try {
        list.value = (await sendJson<{ suppliers: SupplierLink[] }>('DELETE', route('inventory.item-suppliers.destroy', link.id))).suppliers;
    } catch (e) {
        error.value = (e as Error).message;
    }
}
</script>

<template>
    <section class="space-y-3">
        <div class="flex items-center justify-between gap-2">
            <h3 class="text-lg font-medium">Suppliers – catalogue numbers</h3>
            <Button v-if="canManage && editingId === null" type="button" size="sm" variant="outline" @click="start(null)"><Plus /> Add supplier</Button>
        </div>
        <p class="text-xs text-muted-foreground">Saved at once (no need to press Save). Catalogue numbers are found by the Inventory search.</p>

        <ul v-if="list.length" class="divide-y rounded-lg border">
            <li v-for="s in list" :key="s.id" class="flex items-start gap-3 px-3 py-2">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center font-mono text-base font-semibold">
                        <span v-if="s.supplier_part_number">{{ s.supplier_part_number }}</span>
                        <span v-else class="font-sans text-sm font-normal text-muted-foreground">no catalogue number</span>
                        <CopyText v-if="s.supplier_part_number" :text="s.supplier_part_number" />
                    </div>
                    <div class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
                        <span>{{ s.name }}</span>
                        <Star v-if="s.is_preferred" class="size-3 fill-amber-400 text-amber-500" />
                        <a v-if="s.product_url" :href="s.product_url" target="_blank" rel="noopener" class="inline-flex items-center gap-0.5 underline">
                            <ExternalLink class="size-3" /> link
                        </a>
                        <span v-if="s.moq">MOQ {{ s.moq }}</span>
                        <span v-if="s.lead_time_days !== null">{{ s.lead_time_days }} days</span>
                        <span v-if="s.price">last price {{ s.price }} {{ s.currency_code }}</span>
                    </div>
                </div>
                <template v-if="canManage">
                    <button type="button" class="rounded p-1 hover:bg-muted" title="Edit" @click="start(s)"><Pencil class="size-4" /></button>
                    <button type="button" class="rounded p-1 text-red-600 hover:bg-muted" title="Remove" @click="remove(s)"><Trash2 class="size-4" /></button>
                </template>
            </li>
        </ul>
        <p v-else-if="editingId === null" class="text-sm text-muted-foreground">No suppliers yet.</p>

        <!-- Enter saves the supplier, not the whole item form around it -->
        <div v-if="editingId !== null" class="grid gap-3 rounded-lg border bg-muted/40 p-3 sm:grid-cols-2 lg:grid-cols-6" @keydown.enter.prevent="save">
            <label class="grid gap-1 text-sm lg:col-span-2">
                Supplier
                <select v-model="form.supplier_id" :class="field">
                    <option :value="null" disabled>Choose…</option>
                    <option v-for="o in suppliers" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
            </label>
            <label class="grid gap-1 text-sm lg:col-span-2">
                Catalogue number
                <input v-model="form.supplier_part_number" type="text" placeholder="e.g. C25804" :class="[field, 'font-mono']" />
            </label>
            <label class="grid gap-1 text-sm">
                MOQ
                <input v-model="form.moq" type="text" inputmode="decimal" :class="field" />
            </label>
            <label class="grid gap-1 text-sm">
                Lead time (days)
                <input v-model="form.lead_time_days" type="text" inputmode="numeric" :class="field" />
            </label>
            <label class="grid gap-1 text-sm sm:col-span-2 lg:col-span-4">
                Link to the product page (optional)
                <input v-model="form.product_url" type="url" placeholder="https://…" :class="field" />
            </label>
            <label class="flex items-end gap-2 pb-2 text-sm lg:col-span-2">
                <input v-model="form.is_preferred" type="checkbox" class="size-4" /> Preferred supplier
            </label>
            <div class="flex gap-2 sm:col-span-2 lg:col-span-6">
                <Button type="button" size="sm" :disabled="saving || !form.supplier_id" @click="save">Save supplier</Button>
                <Button type="button" size="sm" variant="ghost" @click="editingId = null">Cancel</Button>
            </div>
        </div>
        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
    </section>
</template>

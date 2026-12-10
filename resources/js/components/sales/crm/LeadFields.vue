<script setup lang="ts">
/**
 * Fields of a lead (new lead dialog and the "Details" box of a lead).
 * The form object belongs to the parent (useForm); this component fills its fields.
 */
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { usePermissions } from '@/composables/usePermissions';
import { getJson } from '@/lib/api';
import type { LeadItem, Option, Stage } from '@/lib/crm';
import { Plus, Search, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

/* eslint-disable vue/no-mutating-props */
const props = defineProps<{
    form: any;
    sources: Option[];
    users: Option[];
    customers: { id: number; name: string; city?: string | null }[];
    currencies: string[];
    priorities: Record<string, string>;
    nextTypes: Record<string, string>;
    stages?: Stage[];
    isManager: boolean;
    isNew?: boolean;
    showNext?: boolean;
    timezone: string;
}>();
const { can } = usePermissions();
const errors = () => props.form.errors as Record<string, string>;

// --- products (items) ---
const q = ref('');
const results = ref<{ uuid: string; code: string; name: string; part_number: string | null }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        results.value = v.trim().length >= 2 && can('sales.order.manage') ? (await getJson<{ rows: typeof results.value }>(route('sales.products.lookup'), { q: v })).rows : [];
    }, 250);
});
function addProduct(p: (typeof results.value)[number]) {
    props.form.items.push({ item_uuid: p.uuid, code: p.code, name: p.name, part_number: p.part_number, description: '', quantity: '' } as LeadItem);
    q.value = '';
    results.value = [];
}
function addText() {
    props.form.items.push({ item_uuid: null, description: '', quantity: '' } as LeadItem);
}
</script>

<template>
    <div class="grid gap-3 sm:grid-cols-2">
        <label class="grid gap-1 text-sm sm:col-span-2">
            <span class="font-medium">What does the customer want? <span class="text-destructive">*</span></span>
            <input v-model="form.title" :class="fieldClass" maxlength="200" placeholder="e.g. 3-phase controller, 200 pcs per year" required />
            <InputError :message="errors().title" />
        </label>

        <label class="grid gap-1 text-sm">
            Existing customer
            <select v-model="form.customer_id" :class="selectClass">
                <option :value="null">— new / not a customer yet —</option>
                <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}{{ c.city ? ` · ${c.city}` : '' }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-sm">
            Company
            <input v-model="form.company_name" :class="fieldClass" maxlength="200" :placeholder="form.customer_id ? 'from the customer' : ''" />
            <InputError :message="errors().company_name" />
        </label>
        <label class="grid gap-1 text-sm">
            Contact person
            <input v-model="form.contact_name" :class="fieldClass" maxlength="150" />
        </label>
        <label class="grid gap-1 text-sm">
            Position
            <input v-model="form.contact_role" :class="fieldClass" maxlength="100" placeholder="e.g. Purchase manager" />
        </label>
        <label class="grid gap-1 text-sm">
            E-mail
            <input v-model="form.email" type="email" :class="fieldClass" maxlength="200" />
            <InputError :message="errors().email" />
        </label>
        <label class="grid gap-1 text-sm">
            Phone
            <input v-model="form.phone" type="tel" :class="fieldClass" maxlength="50" />
        </label>
        <label class="grid gap-1 text-sm">
            WhatsApp
            <input v-model="form.whatsapp" type="tel" :class="fieldClass" maxlength="50" placeholder="if different from the phone" />
        </label>
        <label class="grid gap-1 text-sm">
            Website
            <input v-model="form.website" :class="fieldClass" maxlength="200" />
        </label>
        <div class="grid grid-cols-[70px_1fr_1fr] gap-2 sm:col-span-2">
            <label class="grid gap-1 text-sm">
                Country
                <input v-model="form.country" :class="fieldClass" maxlength="2" placeholder="IN" class="uppercase" />
            </label>
            <label class="grid gap-1 text-sm">
                State
                <input v-model="form.state" :class="fieldClass" maxlength="100" />
            </label>
            <label class="grid gap-1 text-sm">
                City
                <input v-model="form.city" :class="fieldClass" maxlength="100" />
            </label>
        </div>
        <div class="grid grid-cols-[1fr_110px] gap-2 sm:col-span-2">
            <label class="grid gap-1 text-sm">
                Address
                <input v-model="form.address" :class="fieldClass" maxlength="500" />
            </label>
            <label class="grid gap-1 text-sm">
                PIN code
                <input v-model="form.postal_code" :class="fieldClass" maxlength="20" />
            </label>
        </div>
        <label class="grid gap-1 text-sm">
            Industry
            <input v-model="form.industry" :class="fieldClass" maxlength="100" placeholder="e.g. Solar, EV, Automation" />
        </label>
        <label class="grid gap-1 text-sm">
            Priority
            <select v-model="form.priority" :class="selectClass">
                <option v-for="(label, key) in priorities" :key="key" :value="key">{{ label }}</option>
            </select>
        </label>

        <label class="grid gap-1 text-sm">
            Source (where did it come from?)
            <select v-model="form.source_id" :class="selectClass">
                <option :value="null">—</option>
                <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
        </label>
        <label class="grid gap-1 text-sm">
            Event / campaign
            <input v-model="form.campaign" :class="fieldClass" maxlength="150" placeholder="e.g. Electronica India 2027" />
        </label>

        <label v-if="isManager" class="grid gap-1 text-sm">
            Owner (salesperson)
            <select v-model="form.owner_id" :class="selectClass">
                <option :value="null">— Unassigned —</option>
                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
            </select>
        </label>
        <label v-if="isNew && stages" class="grid gap-1 text-sm">
            Stage
            <select v-model="form.stage_id" :class="selectClass">
                <option v-for="s in stages.filter((x) => x.kind === 'open')" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
        </label>

        <div class="grid grid-cols-[1fr_90px] gap-2">
            <label class="grid gap-1 text-sm">
                Estimated value
                <input v-model="form.estimated_value" type="number" min="0" step="any" :class="fieldClass" />
            </label>
            <label class="grid gap-1 text-sm">
                Currency
                <select v-model="form.currency_code" :class="selectClass">
                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                </select>
            </label>
        </div>
        <div class="grid grid-cols-2 gap-2">
            <label class="grid gap-1 text-sm">
                Probability %
                <input v-model="form.probability" type="number" min="0" max="100" :class="fieldClass" placeholder="from the stage" />
            </label>
            <label class="grid gap-1 text-sm">
                Expected close
                <input v-model="form.expected_close" type="date" :class="fieldClass" />
            </label>
        </div>

        <!-- products -->
        <div class="space-y-2 sm:col-span-2">
            <div class="text-sm font-medium">Products the customer asks about</div>
            <div v-for="(it, i) in form.items" :key="i" class="flex items-center gap-2">
                <div v-if="it.item_uuid" class="min-w-0 flex-1 truncate rounded-md border bg-muted/40 px-3 py-2 text-sm">
                    <span class="font-mono text-xs">{{ it.code }}</span> {{ it.name }} <span class="text-muted-foreground">{{ it.part_number }}</span>
                </div>
                <input v-else v-model="it.description" :class="fieldClass" class="flex-1" placeholder="Product or requirement (free text)" maxlength="500" />
                <input v-model="it.quantity" type="number" min="0" step="any" :class="fieldClass" class="!w-24" placeholder="Qty" />
                <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted" title="Remove" @click="form.items.splice(i, 1)"><X class="size-4" /></button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div v-if="can('sales.order.manage')" class="relative min-w-56 flex-1">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="q" type="search" :class="fieldClass" class="pl-9" placeholder="Add a product from Inventory…" />
                    <div v-if="results.length" class="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-background shadow-lg">
                        <button
                            v-for="r in results"
                            :key="r.uuid"
                            type="button"
                            class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent"
                            @click="addProduct(r)"
                        >
                            <span class="font-mono text-xs">{{ r.code }}</span> {{ r.name }} <span class="text-xs text-muted-foreground">{{ r.part_number }}</span>
                        </button>
                    </div>
                </div>
                <button type="button" class="inline-flex items-center gap-1 text-sm text-primary hover:underline" @click="addText"><Plus class="size-4" /> Free text</button>
            </div>
        </div>

        <label class="grid gap-1 text-sm sm:col-span-2">
            Description / needs
            <textarea v-model="form.description" rows="4" :class="fieldClass" maxlength="20000"></textarea>
        </label>

        <!-- next step -->
        <div v-if="showNext" class="grid gap-2 rounded-lg border border-amber-300 bg-amber-50/60 p-3 sm:col-span-2 sm:grid-cols-[160px_200px_1fr] dark:border-amber-800 dark:bg-amber-950/20">
            <div class="text-sm font-medium sm:col-span-3">Next step <span class="text-destructive">*</span> <span class="font-normal text-muted-foreground">(time in {{ timezone }})</span></div>
            <select v-model="form.next_action_type" :class="selectClass" required>
                <option v-for="(label, key) in nextTypes" :key="key" :value="key">{{ label }}</option>
            </select>
            <input v-model="form.next_action_at" type="datetime-local" :class="fieldClass" required />
            <input v-model="form.next_action_note" :class="fieldClass" maxlength="500" placeholder="What exactly? (optional)" />
            <InputError class="sm:col-span-3" :message="errors().next_action_at || errors().next_action_type" />
        </div>
    </div>
</template>

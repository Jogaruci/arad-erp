<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import { Button } from '@/components/ui/button';
import { getJson, sendJson } from '@/lib/api';
import { router } from '@inertiajs/vue3';
import { LoaderCircle, ScanBarcode, X } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref } from 'vue';

const props = defineProps<{ woUuid: string; canManage: boolean }>();

interface Serial {
    uuid: string;
    serial: string;
    status: string;
    source: string;
    attributes: Record<string, string>;
    produced_at: string;
    customer: string | null;
}
interface Data {
    item: { part_number: string | null; serial_tracking: boolean; serial_source: string; serial_prefix: string | null; serial_digits: number | null } | null;
    quantity: string;
    completed: string;
    skipped: boolean;
    note: string | null;
    required: boolean;
    next: string | null;
    serials: Serial[];
    statuses: Record<string, string>;
    sources: Record<string, string>;
    attributeLabels: Record<string, string>;
}

const data = ref<Data | null>(null);
const busy = ref(false);
const message = ref('');
const errors = ref<{ serial: string; error: string }[]>([]);
const scan = ref('');
const bulk = ref('');
const from = ref('');
const to = ref('');
const mode = ref<'scan' | 'list' | 'range'>('scan');
const filter = ref('');
const scanInput = ref<HTMLInputElement | null>(null);

async function load() {
    data.value = await getJson<Data>(route('production.wos.serials', props.woUuid));
}
onMounted(load);

async function add(body: Record<string, unknown>) {
    busy.value = true;
    message.value = '';
    try {
        const r = await sendJson<{ added: number; updated: number; errors: { serial: string; error: string }[] }>(
            'POST',
            route('production.wos.serials.add', props.woUuid),
            body,
        );
        errors.value = r.errors;
        message.value = `${r.added} added` + (r.updated ? `, ${r.updated} updated` : '') + (r.errors.length ? `, ${r.errors.length} rejected` : '');
        await load();
        return r;
    } catch (e) {
        errors.value = [];
        message.value = (e as Error).message;
        return null;
    } finally {
        busy.value = false;
    }
}
// a scanner types the number and presses Enter
async function onScan() {
    const v = scan.value.trim();
    if (!v) return;
    scan.value = '';
    await add({ text: v, source: 'scan' });
    await nextTick();
    scanInput.value?.focus();
}
const addList = async () => (await add({ text: bulk.value, source: 'manual' })) && (bulk.value = '');
const addRange = async () => (await add({ from: from.value, to: to.value || from.value })) && ((from.value = ''), (to.value = ''));

async function remove(s: Serial) {
    if (!confirm(`Remove ${s.serial} from this work order?`)) return;
    try {
        await sendJson('DELETE', route('production.wos.serials.remove', [props.woUuid, s.uuid]));
        await load();
    } catch (e) {
        message.value = (e as Error).message;
    }
}
async function toggleSkip() {
    if (!data.value) return;
    const skipping = !data.value.skipped;
    const note = skipping ? prompt('Why without our serial numbers? (e.g. customer\'s own numbers)', '') : '';
    if (skipping && note === null) return;
    await sendJson('POST', route('production.wos.serials.skip', props.woUuid), { skipped: skipping, note });
    router.reload({ preserveScroll: true }); // the WO changed (version)
    await load();
}

const shown = computed(() => {
    const f = filter.value.trim().toUpperCase();
    const list = data.value?.serials ?? [];
    return f ? list.filter((s) => s.serial.includes(f) || Object.values(s.attributes).some((v) => String(v).toUpperCase().includes(f))) : list;
});
// columns: the known fields that this WO has (in fixed order), first 5
const attrKeys = computed(() => {
    const present = new Set((data.value?.serials ?? []).flatMap((s) => Object.keys(s.attributes)));
    const known = Object.keys(data.value?.attributeLabels ?? {}).filter((k) => present.has(k));
    return [...known, ...[...present].filter((k) => !known.includes(k))].slice(0, 5);
});
const label = (k: string) => data.value?.attributeLabels[k] ?? k;
const missing = computed(() => (data.value ? Math.max(0, Math.ceil(Number(data.value.completed)) - data.value.serials.length) : 0));
</script>

<template>
    <div v-if="data && (data.item?.serial_tracking || data.serials.length)" class="space-y-3 rounded-xl border p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="flex items-center gap-2 font-semibold">
                <ScanBarcode class="size-5" /> Serial numbers
                <span class="text-sm font-normal text-muted-foreground">
                    {{ data.serials.length }} of {{ data.quantity }}<template v-if="Number(data.completed) > 0"> · {{ data.completed }} done</template>
                </span>
            </h3>
            <div class="flex items-center gap-2 text-sm">
                <span v-if="data.item?.serial_source === 'aster'" class="rounded bg-sky-100 px-2 py-0.5 text-xs text-sky-900">usually from Aster Data</span>
                <span v-if="data.skipped" class="rounded bg-amber-100 px-2 py-0.5 text-xs text-amber-900">switched off for this WO{{ data.note ? `: ${data.note}` : '' }}</span>
                <Button v-if="canManage" variant="ghost" size="sm" @click="toggleSkip">{{ data.skipped ? 'Switch on again' : 'No serial numbers for this WO' }}</Button>
            </div>
        </div>
        <p v-if="!data.skipped && missing > 0" :class="['text-sm', data.required ? 'text-destructive' : 'text-amber-700']">
            {{ missing }} finished product(s) without a serial number{{ data.required ? ' – “Done” is blocked until they are entered.' : '.' }}
        </p>
        <p v-if="data.item?.serial_prefix || data.item?.serial_digits" class="text-xs text-muted-foreground">
            Format: <span class="font-mono">{{ data.item?.serial_prefix }}{{ data.item?.serial_digits ? '#'.repeat(data.item.serial_digits) : '' }}</span>
            <template v-if="data.next"> · next free: <span class="font-mono">{{ data.next }}</span><CopyText :text="data.next" /></template>
        </p>

        <template v-if="canManage && !data.skipped">
            <div class="flex flex-wrap gap-1">
                <button
                    v-for="(label, m) in { scan: 'Scan', list: 'Paste / type list', range: 'Range from – to' }"
                    :key="m"
                    type="button"
                    :class="['rounded-md px-3 py-1 text-sm', mode === m ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-accent']"
                    @click="mode = m as 'scan' | 'list' | 'range'"
                >
                    {{ label }}
                </button>
            </div>
            <div v-if="mode === 'scan'" class="flex items-center gap-2">
                <input
                    ref="scanInput"
                    v-model="scan"
                    type="text"
                    autocomplete="off"
                    placeholder="Click here and scan the QR codes one after another…"
                    class="h-10 w-full max-w-lg rounded-md border-2 border-primary/50 bg-background px-3 font-mono"
                    @keydown.enter.prevent="onScan"
                />
                <LoaderCircle v-if="busy" class="size-5 animate-spin text-muted-foreground" />
            </div>
            <div v-else-if="mode === 'list'" class="space-y-2">
                <textarea
                    v-model="bulk"
                    rows="5"
                    placeholder="One number per line (or separated by commas)"
                    class="w-full max-w-lg rounded-md border border-input bg-background px-2 py-1 font-mono text-sm"
                ></textarea>
                <Button size="sm" :disabled="busy || !bulk.trim()" @click="addList">Add numbers</Button>
            </div>
            <div v-else class="flex flex-wrap items-end gap-2">
                <label class="grid gap-1 text-xs">
                    From
                    <input v-model="from" type="text" :placeholder="data.next ?? ''" class="h-9 w-64 rounded-md border border-input bg-background px-2 font-mono text-sm" />
                </label>
                <label class="grid gap-1 text-xs">
                    To
                    <input v-model="to" type="text" class="h-9 w-64 rounded-md border border-input bg-background px-2 font-mono text-sm" />
                </label>
                <Button size="sm" :disabled="busy || !from.trim()" @click="addRange">Add range</Button>
            </div>
        </template>

        <p v-if="message" class="text-sm">{{ message }}</p>
        <ul v-if="errors.length" class="max-h-40 overflow-auto rounded border border-destructive/40 bg-destructive/5 px-3 py-1 text-xs">
            <li v-for="(e, i) in errors" :key="i"><span class="font-mono">{{ e.serial }}</span> – {{ e.error }}</li>
        </ul>

        <div v-if="data.serials.length" class="space-y-2">
            <input v-model="filter" type="search" placeholder="Filter numbers…" class="h-8 w-64 rounded-md border border-input bg-background px-2 text-sm" />
            <div class="max-h-96 overflow-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="sticky top-0 bg-muted">
                        <tr class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-1.5">Serial number</th>
                            <th v-for="k in attrKeys" :key="k" class="whitespace-nowrap px-3 py-1.5">{{ label(k) }}</th>
                            <th class="px-3 py-1.5">Status</th>
                            <th class="px-3 py-1.5">Entered</th>
                            <th class="w-8"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in shown" :key="s.uuid" class="border-t">
                            <td class="px-3 py-1 font-mono">{{ s.serial }}<CopyText :text="s.serial" /></td>
                            <td v-for="k in attrKeys" :key="k" class="px-3 py-1 font-mono text-xs">{{ s.attributes[k] ?? '' }}</td>
                            <td class="px-3 py-1 text-xs">{{ data.statuses[s.status] }}<template v-if="s.customer"> · {{ s.customer }}</template></td>
                            <td class="px-3 py-1 text-xs text-muted-foreground">{{ data.sources[s.source] }}</td>
                            <td class="px-1 py-1">
                                <button
                                    v-if="canManage && s.status === 'in_stock'"
                                    type="button"
                                    class="text-muted-foreground hover:text-red-600"
                                    title="Remove"
                                    @click="remove(s)"
                                >
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

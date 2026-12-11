<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { sendForm } from '@/lib/api';
import { Head, Link } from '@inertiajs/vue3';
import { CheckCircle2, FileUp, LoaderCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Change {
    field: 'manufacturer' | 'package' | 'rohs' | 'price' | 'lcsc';
    from: string | null;
    to: string;
    kind: 'set' | 'set_new' | 'keep';
}
interface Row {
    line: number;
    lcsc: string;
    mpn: string;
    manufacturer: string;
    package: string;
    price: number | null;
    action: 'import' | 'not_found' | 'choose' | 'duplicate' | 'no_part' | 'skipped';
    message: string;
    item: { uuid: string; code: string; name: string; part_number: string } | null;
    changes: Change[];
    // several items with this part number (or the LCSC number of another manufacturer): the user chooses
    candidates: { uuid: string; code: string; name: string; manufacturer: string | null; category: string | null; status: string }[];
}

const props = defineProps<{ supplier: string | null; canPrice: boolean; canApprove: boolean }>();
// LCSC prices are verified prices: approved (black) by default
const approve = ref(props.canApprove);
function toggleApprove() {
    approve.value = !approve.value;
    if (file.value) analyse();
}
const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'LCSC import', href: '/inventory/import/lcsc' },
];

const file = ref<File | null>(null);
const busy = ref(false);
const error = ref<string | null>(null);
const preview = ref<{ rows: Row[]; summary: Record<string, number>; fileName: string } | null>(null);
const done = ref<Record<string, number> | null>(null);
const onlyImport = ref(false);

function pick(e: Event) {
    file.value = (e.target as HTMLInputElement).files?.[0] ?? null;
    preview.value = null;
    done.value = null;
    error.value = null;
    choices.value = {};
    if (file.value) analyse();
}
// line → item uuid | 'skip' for lines that need a choice
const choices = ref<Record<number, string>>({});
const form = () => {
    const f = new FormData();
    f.append('file', file.value as File);
    f.append('approve', approve.value ? '1' : '0');
    f.append('choices', JSON.stringify(choices.value));
    return f;
};
function choose(line: number, value: string) {
    if (value) choices.value = { ...choices.value, [line]: value };
    else {
        const c = { ...choices.value };
        delete c[line];
        choices.value = c;
    }
    analyse();
}
async function analyse() {
    busy.value = true;
    try {
        preview.value = await sendForm(route('inventory.import.lcsc.preview'), form());
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
const toWrite = computed(() => (preview.value?.rows ?? []).filter((r) => r.action === 'import' && r.changes.some((c) => c.kind !== 'keep')).length);
async function run() {
    if (!confirm(`Import LCSC data into ${toWrite.value} item(s)?`)) return;
    busy.value = true;
    try {
        done.value = (await sendForm<{ done: Record<string, number> }>(route('inventory.import.lcsc.apply'), form())).done;
        preview.value = null;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
const shown = computed(() => (preview.value?.rows ?? []).filter((r) => !onlyImport.value || r.action === 'import' || r.action === 'choose' || choices.value[r.line]));
const LABEL: Record<Change['field'], string> = { manufacturer: 'Manufacturer', package: 'Package', rohs: 'RoHS', price: 'Price', lcsc: 'LCSC#' };
const ACTION: Record<Row['action'], string> = {
    import: 'Import',
    not_found: 'No such part number',
    choose: 'Choose the item',
    skipped: 'Skipped',
    duplicate: 'Twice in the file',
    no_part: 'No MPN',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="LCSC import" />
        <SettingsLayout>
            <div class="space-y-1">
                <h3 class="text-lg font-medium">Import from an LCSC cart</h3>
                <p class="max-w-3xl text-sm text-muted-foreground">
                    On lcsc.com put the parts into the cart and export it (CSV). Only rows whose <b>MPN is exactly our Part No.</b> are used. Written: LCSC#
                    and the product link (supplier {{ props.supplier ?? 'LCSC – created on the first import' }}), manufacturer and package
                    <b>only when the item has none</b>, RoHS<template v-if="canPrice">, and the unit price as the item price in <b>USD</b> (note
                    “import from LCSC” + date)</template>. Description, quantity, MOQ, multiple and extended price are not used.
                </p>
                <p v-if="!canPrice" class="text-xs text-amber-700">You have no right to enter prices – prices are skipped.</p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border bg-background px-3 py-2 text-sm hover:bg-muted">
                    <FileUp class="size-4" /> {{ file ? file.name : 'Choose the LCSC cart CSV…' }}
                    <input type="file" accept=".csv,text/csv" class="hidden" @change="pick" />
                </label>
                <label
                    v-if="canPrice"
                    class="flex cursor-pointer select-none items-center gap-2 text-sm"
                    :title="canApprove ? '' : 'Approving prices needs the Finance right to manage prices'"
                >
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="approve"
                        :disabled="!canApprove"
                        :class="['relative h-5 w-9 rounded-full transition-colors disabled:opacity-50', approve ? 'bg-primary' : 'bg-input']"
                        @click="toggleApprove"
                    >
                        <span :class="['absolute top-0.5 size-4 rounded-full bg-background shadow transition-all', approve ? 'left-[18px]' : 'left-0.5']"></span>
                    </button>
                    {{ approve ? 'Prices approved (black – verified LCSC prices)' : 'Prices not approved (grey – approve in Finance)' }}
                </label>
                <LoaderCircle v-if="busy" class="size-5 animate-spin text-muted-foreground" />
            </div>
            <InputError :message="error ?? undefined" />

            <div v-if="done" class="flex items-start gap-2 rounded-xl border border-green-300 bg-green-50 p-3 text-sm text-green-900">
                <CheckCircle2 class="mt-0.5 size-4 shrink-0" />
                <div>
                    Imported into <b>{{ done.items }}</b> item(s): {{ done.links }} LCSC numbers / links, {{ done.prices }} prices, {{ done.manufacturers }}
                    manufacturers, {{ done.packages }} packages filled in<template v-if="done.new_dictionary">
                        ({{ done.new_dictionary }} new manufacturer / package names added to the lists)</template
                    >.
                    <span v-if="done.prices && done.approved"> Prices are approved.</span>
                    <Link v-else-if="done.prices" href="/finance/prices" class="ml-1 underline">Approve the prices in Finance → Prices</Link>
                </div>
            </div>

            <template v-if="preview">
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <span><b>{{ preview.summary.total }}</b> rows</span>
                    <span class="text-green-700">{{ preview.summary.import }} found</span>
                    <span v-if="preview.summary.not_found" class="text-red-600">{{ preview.summary.not_found }} part number not in ERP</span>
                    <span v-if="preview.summary.duplicate" class="text-amber-700">{{ preview.summary.duplicate }} twice</span>
                    <span v-if="preview.summary.choose" class="rounded bg-amber-100 px-1.5 font-medium text-amber-900">{{ preview.summary.choose }} to choose</span>
                    <label class="ml-auto flex items-center gap-1.5"><input v-model="onlyImport" type="checkbox" class="size-4" /> only found</label>
                    <Button :disabled="busy || !toWrite" @click="run">Import {{ toWrite }} item(s)</Button>
                </div>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted text-xs uppercase tracking-wide text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2">Line</th>
                                <th class="px-3 py-2">LCSC# / MPN</th>
                                <th class="px-3 py-2">Item in ERP</th>
                                <th class="px-3 py-2">What changes</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="r in shown"
                                :key="r.line"
                                :class="[
                                    'border-t align-top',
                                    r.action === 'choose' ? 'bg-amber-50 dark:bg-amber-950/20' : r.action !== 'import' ? 'bg-muted/40 text-muted-foreground' : '',
                                ]"
                            >
                                <td class="px-3 py-1.5">{{ r.line }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="font-mono text-xs">{{ r.lcsc }}</div>
                                    <div class="font-medium">{{ r.mpn }}</div>
                                </td>
                                <td class="px-3 py-1.5">
                                    <template v-if="r.item">
                                        <span class="font-mono text-xs">{{ r.item.code }}</span> · {{ r.item.name }}
                                    </template>
                                    <span v-else :class="r.action === 'not_found' ? 'text-red-600' : 'text-amber-700'">{{ ACTION[r.action] }}</span>
                                    <span v-if="r.message && (r.item || r.action === 'choose')" class="block text-xs text-muted-foreground">{{ r.message }}</span>
                                    <select
                                        v-if="r.action === 'choose' || (choices[r.line] && r.action !== 'not_found')"
                                        class="mt-1 h-8 w-full max-w-md rounded-md border border-input bg-background px-2 text-xs text-foreground"
                                        :value="choices[r.line] ?? ''"
                                        @change="choose(r.line, ($event.target as HTMLSelectElement).value)"
                                    >
                                        <option value="">— choose the item (manufacturer in the file: {{ r.manufacturer || 'none' }}) —</option>
                                        <option v-for="c in r.candidates" :key="c.uuid" :value="c.uuid">
                                            {{ c.code }} · {{ c.name }} · {{ c.manufacturer || 'no manufacturer' }}{{ c.category ? ` · ${c.category}` : '' }}
                                        </option>
                                        <option value="skip">skip this line</option>
                                    </select>
                                </td>
                                <td class="px-3 py-1.5 text-xs">
                                    <div v-for="c in r.changes" :key="c.field" :class="c.kind === 'keep' ? 'text-muted-foreground' : ''">
                                        <b>{{ LABEL[c.field] }}</b>:
                                        <template v-if="c.kind === 'keep'">ours “{{ c.from }}” kept (LCSC: {{ c.to }})</template>
                                        <template v-else>
                                            <span v-if="c.from" class="text-muted-foreground">{{ c.from }} → </span>{{ c.to }}
                                            <span v-if="c.kind === 'set_new'" class="text-amber-700">(new in the list)</span>
                                        </template>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>
        </SettingsLayout>
    </AppLayout>
</template>

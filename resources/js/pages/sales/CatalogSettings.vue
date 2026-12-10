<script setup lang="ts">
/** Catalog Settings: add / remove products of the Products Catalog (only categories allowed in Inventory → Settings → Categories). */
import { selectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/sales/SettingsLayout.vue';
import { sendJson } from '@/lib/api';
import { Head, Link, router } from '@inertiajs/vue3';
import { LoaderCircle, Minus, Plus, Search } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    status: string;
    is_assembly: boolean;
    in_catalog: boolean;
    category: string | null;
    section: string | null;
    thumb: string | null;
    stock: string;
}

const props = defineProps<{
    filters: { q: string; category: number | null; show: 'all' | 'in' | 'out' };
    rows: Row[];
    total: number;
    limit: number;
    counts: { in: number; hidden: number };
    categories: { id: number; name: string; section: string; depth: number; n: number }[];
    canCategories: boolean;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Settings', href: '/sales/settings' },
    { title: 'Catalog Settings', href: '/sales/settings/catalog' },
];

const q = ref(props.filters.q);
const category = ref<number | null>(props.filters.category);
const show = ref(props.filters.show);
function apply() {
    router.get('/sales/settings/catalog', { q: q.value || undefined, category: category.value ?? undefined, show: show.value }, { preserveState: true, preserveScroll: true });
}
let timer: ReturnType<typeof setTimeout> | undefined;
function typed() {
    clearTimeout(timer);
    timer = setTimeout(apply, 350);
}
const sections = computed(() => [...new Set(props.categories.map((c) => c.section))]);

const picked = ref<Set<string>>(new Set());
const allPicked = computed(() => props.rows.length > 0 && props.rows.every((r) => picked.value.has(r.uuid)));
function pickAll() {
    picked.value = allPicked.value ? new Set() : new Set(props.rows.map((r) => r.uuid));
}
function pick(u: string) {
    const s = new Set(picked.value);
    if (s.has(u)) s.delete(u);
    else s.add(u);
    picked.value = s;
}

const busy = ref(false);
const error = ref<string | null>(null);
async function set(uuids: string[], on: boolean) {
    if (!uuids.length) return;
    busy.value = true;
    error.value = null;
    try {
        await sendJson('PUT', route('sales.catalog.save'), { uuids, in_catalog: on });
        picked.value = new Set();
        router.reload({ only: ['rows', 'total', 'counts', 'categories'] });
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Catalog Settings" />
        <SettingsLayout>
            <div class="space-y-4">
                <div>
                    <h3 class="text-lg font-semibold">Catalog Settings</h3>
                    <p class="text-sm text-muted-foreground">
                        The products Sales may offer (quotations, PI, sales orders, products of a lead). Only products of categories that allow the catalog are listed
                        <template v-if="canCategories">
                            (<Link href="/inventory/settings/categories" class="text-primary underline">Inventory → Settings → Categories</Link>)</template
                        >. A product can also be added in Inventory: edit the product → "Add to Products Catalog".
                    </p>
                    <p class="mt-1 text-sm">
                        <b>{{ counts.in }}</b> product(s) in the catalog.
                        <span v-if="counts.hidden" class="text-amber-700 dark:text-amber-400">
                            {{ counts.hidden }} more are marked but hidden – their category does not allow the catalog now.
                        </span>
                    </p>
                </div>

                <div v-if="!categories.length" class="rounded-lg border border-amber-500 bg-amber-50 p-3 text-sm dark:bg-amber-950/20">
                    No category allows the Products Catalog yet. Switch it on in Inventory → Settings → Categories ("Products may be in the Products Catalog").
                </div>

                <template v-else>
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="inline-flex rounded-md border p-0.5 text-sm">
                            <button
                                v-for="o in [
                                    { v: 'in', l: 'In the catalog' },
                                    { v: 'out', l: 'Not in the catalog' },
                                    { v: 'all', l: 'All' },
                                ] as const"
                                :key="o.v"
                                type="button"
                                :class="['rounded px-3 py-1', show === o.v ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']"
                                @click="
                                    show = o.v;
                                    apply();
                                "
                            >
                                {{ o.l }}
                            </button>
                        </div>
                        <div class="relative min-w-56 flex-1 sm:max-w-sm">
                            <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="q" type="search" placeholder="Search: part no., name, code…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" @input="typed" />
                        </div>
                        <select v-model="category" :class="[selectClass, 'max-w-xs']" @change="apply">
                            <option :value="null">All allowed categories</option>
                            <optgroup v-for="s in sections" :key="s" :label="s">
                                <option v-for="c in categories.filter((x) => x.section === s)" :key="c.id" :value="c.id">
                                    {{ '  '.repeat(Math.max(0, c.depth - 1)) }}{{ c.name }}
                                </option>
                            </optgroup>
                        </select>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="text-muted-foreground">{{ picked.size }} selected</span>
                        <Button size="sm" :disabled="busy || !picked.size" @click="set([...picked], true)"><Plus /> Add to the catalog</Button>
                        <Button size="sm" variant="outline" :disabled="busy || !picked.size" @click="set([...picked], false)"><Minus /> Remove from the catalog</Button>
                        <LoaderCircle v-if="busy" class="size-4 animate-spin" />
                        <span v-if="error" class="text-destructive">{{ error }}</span>
                    </div>

                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-muted text-xs uppercase text-muted-foreground">
                                <tr>
                                    <th class="w-8 px-2 py-2"><input type="checkbox" class="size-4" :checked="allPicked" @change="pickAll" /></th>
                                    <th class="w-12"></th>
                                    <th class="px-3 py-2">Product</th>
                                    <th class="px-3 py-2">Category</th>
                                    <th class="px-3 py-2 text-right">Stock</th>
                                    <th class="px-3 py-2 text-center">In catalog</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.uuid" :class="['border-t', picked.has(r.uuid) ? 'bg-primary/5' : '']">
                                    <td class="px-2 py-1"><input type="checkbox" class="size-4" :checked="picked.has(r.uuid)" @change="pick(r.uuid)" /></td>
                                    <td class="py-1">
                                        <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                        <div v-else class="size-9 rounded border bg-muted"></div>
                                    </td>
                                    <td class="px-3 py-1">
                                        <div class="font-medium">{{ r.part_number || r.code }}</div>
                                        <div class="text-xs">{{ r.name }}</div>
                                        <div class="text-[11px] text-muted-foreground">
                                            {{ r.code }} · {{ r.is_assembly ? 'own product (BOM)' : 'bought product' }}<template v-if="r.status === 'inactive'"> · inactive</template>
                                        </div>
                                    </td>
                                    <td class="px-3 py-1 text-xs text-muted-foreground">{{ r.section }}<br />{{ r.category }}</td>
                                    <td class="px-3 py-1 text-right tabular-nums">{{ r.stock }}</td>
                                    <td class="px-3 py-1 text-center">
                                        <input type="checkbox" class="size-4" :checked="r.in_catalog" :disabled="busy" @change="set([r.uuid], !r.in_catalog)" />
                                    </td>
                                </tr>
                                <tr v-if="!rows.length">
                                    <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">
                                        {{ show === 'in' ? 'No products in the catalog here yet – choose "Not in the catalog" to add some.' : 'No products.' }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="total > limit" class="text-xs text-muted-foreground">The first {{ limit }} of {{ total }} – search or choose a category to narrow.</p>
                </template>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>

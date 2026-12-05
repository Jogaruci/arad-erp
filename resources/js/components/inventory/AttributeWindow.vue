<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { getJson, sendJson } from '@/lib/api';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeftRight, ArrowRight, ExternalLink, ImageOff, LoaderCircle, Pencil, Printer, Replace, Star, Trash2, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

interface Details {
    item: {
        uuid: string;
        code: string;
        name: string;
        status: 'active' | 'inactive';
        is_preferred: boolean;
        description: string | null;
        comment: string | null;
        image_large: string | null;
        version: number;
    };
    section: { name: string; icon_svg: string | null };
    categoryPath: string[];
    fields: { key: string; label: string; value: string | null; type: string }[];
    attributes: { name: string; value: string | null }[];
    substitutes: { uuid: string; code: string; name: string; status: string; is_preferred: boolean; direction: string }[];
    stock?: { unit: string; min_stock: string | null; total: string; levels: { warehouse: string; location: string | null; quantity: string }[] };
    suppliers?: {
        name: string;
        supplier_part_number: string | null;
        product_url: string | null;
        is_preferred: boolean;
        price: string | null;
        currency_code: string | null;
        price_date: string | null;
    }[];
    can: { edit: boolean; delete: boolean; preferred: boolean };
}

const props = defineProps<{ uuid: string }>();
const emit = defineEmits<{ close: []; open: [uuid: string]; changed: [] }>();

const data = ref<Details | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

async function load() {
    loading.value = true;
    error.value = null;
    try {
        data.value = await getJson<Details>(route('inventory.items.show', props.uuid));
    } catch (e) {
        error.value = (e as Error).message;
        data.value = null;
    } finally {
        loading.value = false;
    }
}
watch(() => props.uuid, load, { immediate: true });

async function togglePreferred() {
    if (!data.value) return;
    const result = await sendJson<{ is_preferred: boolean }>('POST', route('inventory.items.preferred', props.uuid));
    data.value.item.is_preferred = result.is_preferred;
    emit('changed');
}

function remove() {
    if (!data.value) return;
    if (confirm(`Delete item ${data.value.item.code} "${data.value.item.name}"?\n\nThe item is archived: its history (stock, prices, changes) is kept.`)) {
        router.delete(route('inventory.items.destroy', props.uuid));
    }
}

const isUrl = (v: string | null) => !!v && /^https?:\/\//i.test(v);
const formatDate = (v: string | null) => (v ? v.split('-').reverse().join('/') : '');
</script>

<template>
    <aside class="flex h-full flex-col overflow-hidden rounded-xl border bg-background">
        <div class="flex items-center justify-between border-b px-4 py-2">
            <span class="text-sm font-medium text-muted-foreground">Attributes</span>
            <button type="button" class="rounded p-1 hover:bg-muted" title="Close (Esc)" @click="emit('close')"><X class="size-4" /></button>
        </div>

        <div v-if="loading && !data" class="flex flex-1 items-center justify-center"><LoaderCircle class="size-6 animate-spin text-muted-foreground" /></div>
        <div v-else-if="error" class="p-4 text-sm text-red-600">{{ error }}</div>

        <div v-else-if="data" class="flex-1 space-y-5 overflow-y-auto p-4 text-sm">
            <!-- header -->
            <div class="flex gap-4">
                <div
                    :class="[
                        'flex size-36 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-muted',
                        data.item.status === 'inactive' ? 'grayscale' : '',
                    ]"
                >
                    <img v-if="data.item.image_large" :src="data.item.image_large" :alt="data.item.name" class="size-full object-cover" />
                    <ImageOff v-else class="size-8 text-muted-foreground" />
                </div>
                <div class="min-w-0 space-y-1">
                    <div class="font-mono text-xs text-muted-foreground">{{ data.item.code }}</div>
                    <div class="text-base font-semibold leading-snug">{{ data.item.name }}</div>
                    <div class="text-xs text-muted-foreground">{{ data.section.name }} › {{ data.categoryPath.join(' › ') }}</div>
                    <div class="flex flex-wrap gap-1 pt-1">
                        <span v-if="data.item.status === 'inactive'" class="rounded bg-muted px-1.5 py-0.5 text-xs">Inactive</span>
                        <span v-if="data.item.is_preferred" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800 dark:bg-amber-900 dark:text-amber-100">
                            Preferred
                        </span>
                    </div>
                </div>
            </div>

            <!-- actions -->
            <div class="flex flex-wrap gap-2">
                <Button v-if="data.can.edit" size="sm" as-child>
                    <Link :href="route('inventory.items.edit', data.item.uuid)"><Pencil /> Edit</Link>
                </Button>
                <Button size="sm" variant="outline" disabled title="Label printing comes in the next step"><Printer /> Label</Button>
                <Button v-if="data.can.preferred" size="sm" variant="outline" @click="togglePreferred">
                    <Star :class="data.item.is_preferred ? 'fill-amber-400 text-amber-500' : ''" />
                    {{ data.item.is_preferred ? 'Preferred' : 'Not preferred' }}
                </Button>
                <Button v-if="data.can.delete" size="sm" variant="outline" title="Delete" @click="remove"><Trash2 /></Button>
            </div>

            <!-- technical attributes -->
            <section v-if="data.attributes.length">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Technical attributes</h4>
                <dl class="divide-y rounded-lg border">
                    <div v-for="a in data.attributes" :key="a.name" class="flex justify-between gap-4 px-3 py-1.5">
                        <dt class="text-muted-foreground">{{ a.name }}</dt>
                        <dd class="text-right font-medium">{{ a.value ?? '' }}</dd>
                    </div>
                </dl>
            </section>

            <!-- stock -->
            <section v-if="data.stock">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Stock</h4>
                <div class="rounded-lg border">
                    <div class="flex justify-between px-3 py-1.5 font-medium">
                        <span>Total</span>
                        <span :class="data.stock.min_stock && Number(data.stock.total) < Number(data.stock.min_stock) ? 'text-red-600' : ''">
                            {{ data.stock.total }} {{ data.stock.unit }}
                        </span>
                    </div>
                    <div v-for="(l, i) in data.stock.levels" :key="i" class="flex justify-between border-t px-3 py-1.5 text-muted-foreground">
                        <span>{{ l.warehouse }}<span v-if="l.location"> · {{ l.location }}</span></span>
                        <span>{{ l.quantity }}</span>
                    </div>
                </div>
            </section>

            <!-- built-in fields -->
            <section>
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Details</h4>
                <dl class="divide-y rounded-lg border">
                    <div v-for="f in data.fields" :key="f.key" class="flex justify-between gap-4 px-3 py-1.5">
                        <dt class="shrink-0 text-muted-foreground">{{ f.label }}</dt>
                        <dd class="min-w-0 truncate text-right">
                            <a v-if="isUrl(f.value)" :href="f.value ?? undefined" target="_blank" rel="noopener" class="inline-flex items-center gap-1 underline">
                                open <ExternalLink class="size-3" />
                            </a>
                            <span v-else>{{ f.value ?? '' }}</span>
                        </dd>
                    </div>
                </dl>
            </section>

            <section v-if="data.item.description || data.item.comment" class="space-y-3">
                <div v-if="data.item.description">
                    <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Description</h4>
                    <p class="whitespace-pre-line">{{ data.item.description }}</p>
                </div>
                <div v-if="data.item.comment">
                    <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Comment</h4>
                    <p class="whitespace-pre-line">{{ data.item.comment }}</p>
                </div>
            </section>

            <!-- substitutes -->
            <section>
                <div class="mb-1 flex items-center justify-between">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Substitutes</h4>
                    <Button size="sm" variant="ghost" disabled title="Adding substitutes comes in the next step"><Replace /> Add</Button>
                </div>
                <ul v-if="data.substitutes.length" class="divide-y rounded-lg border">
                    <li v-for="s in data.substitutes" :key="s.uuid">
                        <button type="button" class="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-muted" @click="emit('open', s.uuid)">
                            <ArrowLeftRight v-if="s.direction === 'both'" class="size-3.5 shrink-0 text-muted-foreground" title="Both directions" />
                            <ArrowRight v-else class="size-3.5 shrink-0 text-muted-foreground" title="One direction" />
                            <span class="font-mono text-xs">{{ s.code }}</span>
                            <span :class="['flex-1 truncate', s.status === 'inactive' ? 'text-muted-foreground line-through' : '']">{{ s.name }}</span>
                            <Star v-if="s.is_preferred" class="size-3.5 fill-amber-400 text-amber-500" />
                        </button>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground">No substitutes.</p>
            </section>

            <!-- suppliers -->
            <section v-if="data.suppliers">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Suppliers</h4>
                <ul v-if="data.suppliers.length" class="divide-y rounded-lg border">
                    <li v-for="(s, i) in data.suppliers" :key="i" class="px-3 py-1.5">
                        <div class="flex justify-between gap-2">
                            <span class="font-medium">{{ s.name }} <Star v-if="s.is_preferred" class="inline size-3.5 fill-amber-400 text-amber-500" /></span>
                            <span v-if="s.price">{{ s.price }} {{ s.currency_code }} <span class="text-xs text-muted-foreground">({{ formatDate(s.price_date) }})</span></span>
                        </div>
                        <div class="text-xs text-muted-foreground">
                            <a v-if="s.product_url" :href="s.product_url" target="_blank" rel="noopener" class="underline">{{ s.supplier_part_number || 'link' }}</a>
                            <span v-else>{{ s.supplier_part_number }}</span>
                        </div>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground">No suppliers yet.</p>
            </section>
        </div>
    </aside>
</template>

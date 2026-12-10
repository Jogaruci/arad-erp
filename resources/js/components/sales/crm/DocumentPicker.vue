<script setup lang="ts">
/**
 * Choose documents from the catalogue (datasheets, brochures ...) with search, then
 *  - "Create link": a page for the customer with the chosen files (no login, expires) – paste it into an e-mail / WhatsApp,
 *  - "Download ZIP": the files to attach to an own e-mail.
 */
import { fieldClass, toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getJson, sendJson } from '@/lib/api';
import { fileSize } from '@/lib/crm';
import { router } from '@inertiajs/vue3';
import { Check, Copy, Download, ExternalLink, FileText, Link2, LoaderCircle, Search } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Doc {
    uuid: string;
    title: string;
    category: string | null;
    language: string;
    version_label: string | null;
    tags: string | null;
    description: string | null;
    file_name: string;
    size: number;
    items: { uuid: string; code: string; name: string; part_number: string | null }[];
}

const props = defineProps<{ open: boolean; shareUrl?: string; title?: string; reloadAfterShare?: boolean; selectOnly?: boolean }>();
const emit = defineEmits<{ (e: 'update:open', v: boolean): void; (e: 'chosen', docs: { uuid: string; title: string }[]): void }>();
function choose() {
    emit('chosen', chosenDocs.value.map((d) => ({ uuid: d.uuid, title: d.title })));
    emit('update:open', false);
}

const q = ref('');
const category = ref('');
const rows = ref<Doc[]>([]);
const categories = ref<string[]>([]);
const chosen = ref<string[]>([]);
const known = ref<Record<string, Doc>>({});
const loading = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
const result = ref<{ url: string; expires: string } | null>(null);
const copied = ref(false);

async function load() {
    loading.value = true;
    try {
        const r = await getJson<{ rows: Doc[]; categories: string[] }>(route('sales.crm.documents.lookup'), { q: q.value, category: category.value });
        rows.value = r.rows;
        categories.value = r.categories;
        for (const d of r.rows) known.value[d.uuid] = d;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}
let timer: ReturnType<typeof setTimeout> | undefined;
watch([q, category], () => {
    clearTimeout(timer);
    timer = setTimeout(load, 250);
});
watch(
    () => props.open,
    (v) => {
        if (!v) return;
        chosen.value = [];
        result.value = null;
        error.value = null;
        copied.value = false;
        load();
    },
);

const chosenDocs = computed(() => chosen.value.map((u) => known.value[u]).filter(Boolean));
function toggle(uuid: string) {
    chosen.value = chosen.value.includes(uuid) ? chosen.value.filter((u) => u !== uuid) : [...chosen.value, uuid];
}

async function share() {
    busy.value = true;
    error.value = null;
    try {
        result.value = await sendJson<{ url: string; expires: string }>('POST', props.shareUrl ?? '', { documents: chosen.value });
        if (props.reloadAfterShare) router.reload({ only: ['activities', 'shares', 'lead'] });
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
}
const zipUrl = computed(() => route('sales.crm.documents.zip') + '?' + chosen.value.map((u) => `documents[]=${encodeURIComponent(u)}`).join('&'));

async function copy() {
    if (!result.value) return;
    try {
        await navigator.clipboard.writeText(result.value.url);
    } catch {
        const t = document.createElement('textarea');
        t.value = result.value.url;
        document.body.appendChild(t);
        t.select();
        document.execCommand('copy');
        t.remove();
    }
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}
</script>

<template>
    <Dialog :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <DialogContent class="max-h-[90vh] grid-rows-[auto_auto_1fr_auto] overflow-hidden sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>{{ title ?? 'Documents for the customer' }}</DialogTitle>
                <DialogDescription>Pick datasheets, brochures or manuals. Then send the customer a link to them, or download them as a ZIP.</DialogDescription>
            </DialogHeader>

            <template v-if="!result">
                <div class="flex flex-wrap gap-2">
                    <div class="relative min-w-48 flex-1">
                        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input v-model="q" type="search" :class="fieldClass" class="pl-9" placeholder="Search title, product, part number, tag…" autofocus />
                    </div>
                    <select v-model="category" :class="toolbarSelectClass" class="h-10">
                        <option value="">All categories</option>
                        <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                    </select>
                </div>

                <div class="min-h-40 overflow-y-auto rounded-md border">
                    <div v-if="loading && !rows.length" class="flex items-center gap-2 p-4 text-sm text-muted-foreground"><LoaderCircle class="size-4 animate-spin" /> Loading…</div>
                    <div v-else-if="!rows.length" class="p-4 text-sm text-muted-foreground">No documents found. Documents are added in Sales → Documents.</div>
                    <label
                        v-for="d in rows"
                        :key="d.uuid"
                        :class="['flex cursor-pointer items-start gap-3 border-b px-3 py-2 last:border-b-0 hover:bg-muted/40', chosen.includes(d.uuid) ? 'bg-primary/5' : '']"
                    >
                        <input type="checkbox" class="mt-1 size-4" :checked="chosen.includes(d.uuid)" @change="toggle(d.uuid)" />
                        <FileText class="mt-0.5 size-5 shrink-0 text-red-600" />
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ d.title }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{ [d.category, d.language, d.version_label ? `v ${d.version_label}` : null, fileSize(d.size)].filter(Boolean).join(' · ') }}
                                <template v-if="d.items.length"> · {{ d.items.map((i) => i.part_number || i.code).join(', ') }}</template>
                            </span>
                            <span v-if="d.description" class="block truncate text-xs text-muted-foreground">{{ d.description }}</span>
                        </span>
                        <a :href="route('sales.crm.documents.file', d.uuid)" target="_blank" class="shrink-0 rounded p-1 text-muted-foreground hover:bg-muted" title="Open" @click.stop>
                            <ExternalLink class="size-4" />
                        </a>
                    </label>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="text-sm text-muted-foreground">
                        {{ chosen.length }} chosen<span v-if="chosenDocs.length">: {{ chosenDocs.map((d) => d.title).join(', ') }}</span>
                    </div>
                    <div v-if="selectOnly" class="flex gap-2">
                        <Button :disabled="!chosen.length" @click="choose">Add to the e-mail</Button>
                    </div>
                    <div v-else class="flex gap-2">
                        <Button variant="outline" as="a" :href="chosen.length ? zipUrl : undefined" :disabled="!chosen.length" :class="!chosen.length ? 'pointer-events-none opacity-50' : ''">
                            <Download /> Download ZIP
                        </Button>
                        <Button :disabled="!chosen.length || busy" @click="share"><Link2 /> Create link for the customer</Button>
                    </div>
                </div>
                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
            </template>

            <div v-else class="space-y-3">
                <p class="text-sm">Link with {{ chosen.length }} document(s), valid until <b>{{ result.expires }}</b>. Paste it into your e-mail or WhatsApp:</p>
                <div class="flex gap-2">
                    <input :value="result.url" readonly :class="fieldClass" class="font-mono text-xs" @focus="($event.target as HTMLInputElement).select()" />
                    <Button @click="copy"><component :is="copied ? Check : Copy" /> {{ copied ? 'Copied' : 'Copy' }}</Button>
                </div>
                <p class="text-xs text-muted-foreground">The lead shows when the customer opens the link. If a document gets a new version in the catalogue, the link gives the new one.</p>
                <div class="flex justify-end gap-2">
                    <Button variant="outline" as="a" :href="result.url" target="_blank"><ExternalLink /> Open the page</Button>
                    <Button variant="secondary" @click="emit('update:open', false)">Close</Button>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>

<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import LinkDialog from '@/components/links/LinkDialog.vue';
import LinkTile from '@/components/links/LinkTile.vue';
import type { LinkItem } from '@/components/links/types';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, EyeOff, Pencil, Plus, RefreshCw, Search, Settings2, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{ company: LinkItem[]; mine: LinkItem[]; can: { manage: boolean } }>();
const breadcrumbs = [{ title: 'Links', href: '/links' }];

const q = ref('');
const match = (l: LinkItem) => {
    const s = q.value.trim().toLowerCase();
    return !s || l.title.toLowerCase().includes(s) || l.url.toLowerCase().includes(s) || (l.section ?? '').toLowerCase().includes(s);
};
const group = (list: LinkItem[], fallback: string) => {
    const out: { name: string; links: LinkItem[] }[] = [];
    for (const l of list.filter(match)) {
        const name = l.section || fallback;
        let g = out.find((x) => x.name === name);
        if (!g) out.push((g = { name, links: [] }));
        g.links.push(l);
    }
    return out;
};
const companyGroups = computed(() => group(props.company, 'Company links'));
const editMine = ref(false);
const mineShown = computed(() => props.mine.filter((l) => (editMine.value || l.is_published) && match(l)));
const mineGroups = computed(() => {
    const g = group(mineShown.value, '');
    return g;
});

const dialog = ref(false);
const editing = ref<LinkItem | null>(null);
const add = () => {
    editing.value = null;
    dialog.value = true;
};
const edit = (l: LinkItem) => {
    editing.value = l;
    dialog.value = true;
};
const remove = (l: LinkItem) => {
    if (confirm(`Delete the link "${l.title}"?`)) router.delete(route('links.mine.destroy', l.uuid), { preserveScroll: true });
};
const move = (l: LinkItem, dir: 'up' | 'down') => router.post(route('links.mine.move', [l.uuid, dir]), {}, { preserveScroll: true });
const refresh = (l: LinkItem) => router.post(route('links.refresh', l.uuid), {}, { preserveScroll: true });
const sections = computed(() => Array.from(new Set(props.mine.map((l) => l.section).filter(Boolean) as string[])));
const stop = (ev: Event) => ev.preventDefault();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Links" />
        <div class="space-y-5 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2">
                <div class="relative">
                    <Search class="absolute left-2 top-2.5 size-4 text-muted-foreground" />
                    <input v-model="q" type="search" placeholder="Find a link" :class="[toolbarSelectClass, 'w-64 pl-8']" />
                </div>
                <div class="ml-auto flex gap-2">
                    <Button v-if="can.manage" variant="outline" as-child>
                        <Link :href="route('links.manage')"><Settings2 /> Manage company links</Link>
                    </Button>
                </div>
            </div>

            <!-- company -->
            <section v-for="g in companyGroups" :key="'c' + g.name">
                <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted-foreground">{{ g.name }}</h2>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                    <LinkTile v-for="l in g.links" :key="l.uuid" :link="l" />
                </div>
            </section>
            <p v-if="!company.length" class="text-sm text-muted-foreground">No company links yet.</p>

            <!-- mine -->
            <section class="rounded-xl border border-dashed p-4">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">My links</h2>
                    <span class="text-xs text-muted-foreground">only you see them</span>
                    <div class="ml-auto flex gap-2">
                        <Button v-if="mine.length" size="sm" :variant="editMine ? 'default' : 'outline'" @click="editMine = !editMine"
                            ><Pencil /> {{ editMine ? 'Done' : 'Edit' }}</Button
                        >
                        <Button size="sm" @click="add"><Plus /> Add link</Button>
                    </div>
                </div>
                <p v-if="!mine.length" class="text-sm text-muted-foreground">Add the pages you open often – each link opens in a new tab.</p>
                <div v-for="g in mineGroups" :key="'m' + g.name" class="mb-3 last:mb-0">
                    <h3 v-if="g.name" class="mb-1.5 text-xs font-semibold text-muted-foreground">{{ g.name }}</h3>
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                        <LinkTile v-for="l in g.links" :key="l.uuid" :link="l" :faded="!l.is_published">
                            <span v-if="editMine" class="flex shrink-0 items-center gap-0.5" @click="stop">
                                <EyeOff v-if="!l.is_published" class="mr-1 size-3.5 text-muted-foreground" />
                                <button type="button" class="rounded p-1 hover:bg-muted" title="Move up" @click="move(l, 'up')"><ArrowUp class="size-3.5" /></button>
                                <button type="button" class="rounded p-1 hover:bg-muted" title="Move down" @click="move(l, 'down')"><ArrowDown class="size-3.5" /></button>
                                <button v-if="l.icon_mode === 'favicon'" type="button" class="rounded p-1 hover:bg-muted" title="Download the page icon again" @click="refresh(l)">
                                    <RefreshCw class="size-3.5" />
                                </button>
                                <button type="button" class="rounded p-1 hover:bg-muted" title="Edit" @click="edit(l)"><Pencil class="size-3.5" /></button>
                                <button type="button" class="rounded p-1 text-destructive hover:bg-muted" title="Delete" @click="remove(l)"><Trash2 class="size-3.5" /></button>
                            </span>
                        </LinkTile>
                    </div>
                </div>
            </section>
        </div>
        <LinkDialog v-model:open="dialog" :link="editing" :company="false" :sections="sections" />
    </AppLayout>
</template>

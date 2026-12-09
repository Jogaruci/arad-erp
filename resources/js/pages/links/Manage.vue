<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import LinkDialog from '@/components/links/LinkDialog.vue';
import LinkTile from '@/components/links/LinkTile.vue';
import type { LinkItem } from '@/components/links/types';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowUp, Eye, EyeOff, Globe, Pencil, Plus, RefreshCw, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{
    links: LinkItem[];
    roles: { id: number; name: string; code: string }[];
    departments: { id: number; name: string; is_active: boolean }[];
}>();
const breadcrumbs = [
    { title: 'Links', href: '/links' },
    { title: 'Manage company links', href: '/links/manage' },
];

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
    if (confirm(`Delete the company link "${l.title}"?`)) router.delete(route('links.destroy', l.uuid), { preserveScroll: true });
};
const publish = (l: LinkItem) => router.post(route('links.publish', l.uuid), {}, { preserveScroll: true });
const move = (l: LinkItem, dir: 'up' | 'down') => router.post(route('links.move', [l.uuid, dir]), {}, { preserveScroll: true });
const refresh = (l: LinkItem) => router.post(route('links.refresh', l.uuid), {}, { preserveScroll: true });
const sections = computed(() => Array.from(new Set(props.links.map((l) => l.section).filter(Boolean) as string[])));
const audience = (l: LinkItem) => {
    if (l.is_global) return 'Everyone';
    const r = (l.roles ?? []).map((id) => props.roles.find((x) => x.id === id)?.name).filter(Boolean);
    const d = (l.departments ?? []).map((id) => props.departments.find((x) => x.id === id)?.name).filter(Boolean);
    return [...r.map((x) => `role: ${x}`), ...d.map((x) => `dept.: ${x}`)].join(', ') || '–';
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Manage company links" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2">
                <Button variant="ghost" size="sm" as-child>
                    <Link :href="route('links.index')"><ArrowLeft /> Links</Link>
                </Button>
                <h1 class="text-lg font-semibold">Company links</h1>
                <Button class="ml-auto" @click="add"><Plus /> Add link</Button>
            </div>
            <p class="text-sm text-muted-foreground">
                Global links are visible to every user. Otherwise choose roles and / or departments. Hidden (not published) links are visible only here. Users also add
                their own links, which only they see.
            </p>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left text-xs uppercase tracking-wide text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">Link</th>
                            <th class="px-2 py-2">Section</th>
                            <th class="px-2 py-2">Who sees it</th>
                            <th class="px-2 py-2">Status</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!links.length">
                            <td colspan="5" class="px-3 py-8 text-center text-muted-foreground">No company links yet.</td>
                        </tr>
                        <tr v-for="l in links" :key="l.uuid" class="border-t align-middle">
                            <td class="w-[38%] px-3 py-1.5"><LinkTile :link="l" :faded="!l.is_published" /></td>
                            <td class="px-2 py-1.5">{{ l.section ?? '–' }}</td>
                            <td class="px-2 py-1.5">
                                <span v-if="l.is_global" class="inline-flex items-center gap-1"><Globe class="size-3.5 text-primary" /> Everyone</span>
                                <span v-else class="text-xs">{{ audience(l) }}</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <button
                                    type="button"
                                    :class="[
                                        'inline-flex items-center gap-1 rounded px-2 py-0.5 text-xs font-medium',
                                        l.is_published ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300' : 'bg-muted text-muted-foreground',
                                    ]"
                                    :title="l.is_published ? 'Click to hide' : 'Click to publish'"
                                    @click="publish(l)"
                                >
                                    <Eye v-if="l.is_published" class="size-3.5" /><EyeOff v-else class="size-3.5" /> {{ l.is_published ? 'Published' : 'Hidden' }}
                                </button>
                                <div v-if="l.icon_mode === 'favicon' && l.favicon_missing" class="mt-0.5 text-[11px] text-amber-600">page icon not found</div>
                            </td>
                            <td class="whitespace-nowrap px-2 py-1.5 text-right">
                                <Button size="icon" variant="ghost" class="size-8" title="Move up" @click="move(l, 'up')"><ArrowUp /></Button>
                                <Button size="icon" variant="ghost" class="size-8" title="Move down" @click="move(l, 'down')"><ArrowDown /></Button>
                                <Button v-if="l.icon_mode === 'favicon'" size="icon" variant="ghost" class="size-8" title="Download the page icon again" @click="refresh(l)"
                                    ><RefreshCw
                                /></Button>
                                <Button size="icon" variant="ghost" class="size-8" title="Edit" @click="edit(l)"><Pencil /></Button>
                                <Button size="icon" variant="ghost" class="size-8 text-destructive" title="Delete" @click="remove(l)"><Trash2 /></Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <LinkDialog v-model:open="dialog" :link="editing" :company="true" :sections="sections" :roles="roles" :departments="departments" />
    </AppLayout>
</template>

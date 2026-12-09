<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { pictureFile } from '@/lib/cards';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import type { LinkItem } from './types';

const props = defineProps<{
    open: boolean;
    link: LinkItem | null;
    company: boolean;
    sections: string[];
    roles?: { id: number; name: string }[];
    departments?: { id: number; name: string; is_active: boolean }[];
}>();
const emit = defineEmits<{ (e: 'update:open', v: boolean): void }>();

const form = useForm({
    title: '',
    url: '',
    section: '',
    show_url: true,
    new_tab: true,
    icon_mode: 'favicon' as 'favicon' | 'custom' | 'none',
    is_published: true,
    is_global: true,
    roles: [] as number[],
    departments: [] as number[],
    icon: null as File | null,
    version: 0,
});
const preview = ref<string | null>(null);
const iconError = ref('');
watch(
    () => props.open,
    (o) => {
        if (!o) return;
        const l = props.link;
        form.clearErrors();
        form.title = l?.title ?? '';
        form.url = l?.url ?? '';
        form.section = l?.section ?? '';
        form.show_url = l?.show_url ?? true;
        form.new_tab = l?.new_tab ?? true;
        form.icon_mode = l?.icon_mode ?? 'favicon';
        form.is_published = l?.is_published ?? true;
        form.is_global = l?.is_global ?? true;
        form.roles = [...(l?.roles ?? [])];
        form.departments = [...(l?.departments ?? [])];
        form.icon = null;
        form.version = l?.version ?? 0;
        preview.value = l?.has_custom_icon ? route('links.icon', l.uuid) + `?custom=1&t=${l.version}` : null;
        iconError.value = '';
    },
);
const pick = async (ev: Event) => {
    const input = ev.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';
    if (!f) return;
    try {
        iconError.value = '';
        form.icon = await pictureFile(f, 128);
        preview.value = URL.createObjectURL(form.icon);
        form.icon_mode = 'custom';
    } catch (e) {
        iconError.value = (e as Error).message;
    }
};
const submit = () => {
    const name = props.company ? (props.link ? 'links.update' : 'links.store') : props.link ? 'links.mine.update' : 'links.mine.store';
    const url = props.link ? route(name, props.link.uuid) : route(name);
    form.transform((d) => {
        if (props.company) return d;
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        const { is_global, roles, departments, ...own } = d;
        return own;
    }).post(url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => emit('update:open', false),
    });
};
const toggle = (list: number[], id: number) => {
    const i = list.indexOf(id);
    if (i >= 0) list.splice(i, 1);
    else list.push(id);
};
const inp = 'mt-1 h-9 w-full rounded-md border border-input bg-background px-2 text-sm';
const title = computed(() => (props.link ? 'Edit link' : props.company ? 'New company link' : 'New link (only you see it)'));
</script>

<template>
    <Dialog :open="open" @update:open="(v: boolean) => emit('update:open', v)">
        <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{{ title }}</DialogTitle>
                <DialogDescription>{{ company ? 'Company links are set by the admin for everyone, roles or departments.' : 'Your own links are visible only to you.' }}</DialogDescription>
            </DialogHeader>
            <form class="grid gap-3" @submit.prevent="submit">
                <label class="text-sm"
                    >Description (shown as the main text) *<input v-model="form.title" required maxlength="150" :class="inp" placeholder="e.g. GST portal"
                /></label>
                <label class="text-sm">Web address *<input v-model="form.url" required maxlength="2000" :class="inp" placeholder="https://www.example.com" inputmode="url" /></label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm"
                        >Section (heading, optional)<input v-model="form.section" list="link-sections" maxlength="80" :class="inp" placeholder="e.g. Government, Suppliers"
                    /></label>
                    <datalist id="link-sections"><option v-for="s in sections" :key="s" :value="s" /></datalist>
                    <div class="space-y-1.5 pt-6 text-sm">
                        <label class="flex items-center gap-2"><input v-model="form.show_url" type="checkbox" class="size-4" /> Show the address in small print</label>
                        <label class="flex items-center gap-2"><input v-model="form.new_tab" type="checkbox" class="size-4" /> Open in a new tab</label>
                    </div>
                </div>

                <fieldset class="rounded-lg border p-3 text-sm">
                    <legend class="px-1 text-xs text-muted-foreground">Icon</legend>
                    <div class="flex flex-wrap gap-4">
                        <label class="flex items-center gap-2"><input v-model="form.icon_mode" type="radio" value="favicon" /> Icon of the page (automatic)</label>
                        <label class="flex items-center gap-2"><input v-model="form.icon_mode" type="radio" value="custom" /> Own icon</label>
                        <label class="flex items-center gap-2"><input v-model="form.icon_mode" type="radio" value="none" /> No icon</label>
                    </div>
                    <div v-if="form.icon_mode === 'custom'" class="mt-2 flex items-center gap-3">
                        <img v-if="preview" :src="preview" alt="" class="size-10 rounded-lg border object-contain" />
                        <label class="cursor-pointer rounded-md border px-3 py-1.5 hover:bg-muted"
                            >{{ preview ? 'Change icon' : 'Choose icon' }}
                            <input type="file" class="hidden" accept="image/png,image/jpeg,image/webp,image/gif,image/x-icon,.ico,image/svg+xml,.svg" @change="pick"
                        /></label>
                        <span class="text-xs text-muted-foreground">PNG, JPG, SVG, ICO – replaces the page icon</span>
                    </div>
                    <p v-if="iconError || form.errors.icon" class="mt-1 text-xs text-destructive">{{ iconError || form.errors.icon }}</p>
                </fieldset>

                <fieldset v-if="company" class="rounded-lg border p-3 text-sm">
                    <legend class="px-1 text-xs text-muted-foreground">Who sees the link</legend>
                    <label class="flex items-center gap-2 font-medium"><input v-model="form.is_global" type="checkbox" class="size-4" /> Everyone (global link)</label>
                    <template v-if="!form.is_global">
                        <div v-if="roles?.length" class="mt-2">
                            <div class="mb-1 text-xs text-muted-foreground">Roles</div>
                            <div class="grid gap-1 sm:grid-cols-2">
                                <label v-for="r in roles" :key="r.id" class="flex items-center gap-2"
                                    ><input type="checkbox" class="size-4" :checked="form.roles.includes(r.id)" @change="toggle(form.roles, r.id)" /> {{ r.name }}</label
                                >
                            </div>
                        </div>
                        <div v-if="departments?.length" class="mt-2">
                            <div class="mb-1 text-xs text-muted-foreground">Departments (employees of the department, HR)</div>
                            <div class="grid gap-1 sm:grid-cols-2">
                                <label v-for="d in departments" :key="d.id" :class="['flex items-center gap-2', d.is_active ? '' : 'opacity-60']"
                                    ><input type="checkbox" class="size-4" :checked="form.departments.includes(d.id)" @change="toggle(form.departments, d.id)" /> {{ d.name }}</label
                                >
                            </div>
                        </div>
                        <p class="mt-2 text-xs text-muted-foreground">The link shows to users with any of the ticked roles or in any of the ticked departments.</p>
                    </template>
                    <p v-if="form.errors.roles" class="mt-1 text-xs text-destructive">{{ form.errors.roles }}</p>
                </fieldset>

                <label class="flex items-center gap-2 text-sm"
                    ><input v-model="form.is_published" type="checkbox" class="size-4" /> {{ company ? 'Published (visible)' : 'Visible in my list' }}</label
                >
                <div v-for="(e, k) in form.errors" :key="k">
                    <p v-if="!['icon', 'roles'].includes(k as string)" class="text-sm text-destructive">{{ e }}</p>
                </div>
            </form>
            <DialogFooter>
                <Button variant="ghost" @click="emit('update:open', false)">Cancel</Button>
                <Button :disabled="form.processing || !form.title.trim() || !form.url.trim()" @click="submit">{{ form.processing ? 'Saving…' : 'Save' }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

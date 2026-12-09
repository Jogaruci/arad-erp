<script setup lang="ts">
/** "+" next to a select in the item form: adds a manufacturer / package / mounting / packing type without leaving the page. */
import { fieldClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { sendJson } from '@/lib/api';
import { Plus } from 'lucide-vue-next';
import { ref } from 'vue';

const props = defineProps<{ list: 'manufacturers' | 'packages' | 'mounting-types' | 'packing-types'; label: string; existing: { id: number; name: string }[] }>();
const emit = defineEmits<{ (e: 'created', v: { id: number; name: string }): void }>();

const open = ref(false);
const name = ref('');
const website = ref('');
const error = ref('');
const busy = ref(false);

const start = () => {
    name.value = '';
    website.value = '';
    error.value = '';
    open.value = true;
};
const save = async () => {
    const n = name.value.trim();
    if (!n) return;
    const same = props.existing.find((o) => o.name.toLowerCase() === n.toLowerCase());
    if (same) {
        emit('created', same); // already there: just pick it
        open.value = false;
        return;
    }
    busy.value = true;
    error.value = '';
    try {
        const body: Record<string, string> = { name: n };
        if (props.list === 'manufacturers' && website.value.trim()) body.website = website.value.trim();
        emit('created', await sendJson<{ id: number; name: string }>('POST', route('inventory.quick-list.store', props.list), body));
        open.value = false;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <button
        type="button"
        class="inline-flex h-10 w-10 shrink-0 items-center justify-center self-center rounded-md border border-input bg-background text-muted-foreground hover:bg-accent hover:text-accent-foreground"
        :title="`Add a new ${label.toLowerCase()}`"
        @click="start"
    >
        <Plus class="size-4" />
    </button>
    <Dialog :open="open" @update:open="(v: boolean) => (open = v)">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>New {{ label.toLowerCase() }}</DialogTitle>
                <DialogDescription>Added to the list in Inventory settings and chosen for this item.</DialogDescription>
            </DialogHeader>
            <form class="space-y-3" @submit.prevent="save">
                <input v-model="name" :class="fieldClass" :placeholder="label" maxlength="100" autofocus />
                <input v-if="list === 'manufacturers'" v-model="website" :class="fieldClass" placeholder="Website (optional) – https://…" maxlength="255" />
                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
            </form>
            <DialogFooter>
                <Button variant="ghost" @click="open = false">Cancel</Button>
                <Button :disabled="busy || !name.trim()" @click="save">{{ busy ? 'Adding…' : 'Add' }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>

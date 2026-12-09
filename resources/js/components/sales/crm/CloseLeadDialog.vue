<script setup lang="ts">
/** Won (the customer sent a PO) or Lost (with the reason). */
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { Option } from '@/lib/crm';
import { useForm } from '@inertiajs/vue3';
import { ThumbsDown, Trophy } from 'lucide-vue-next';
import { watch } from 'vue';

const props = defineProps<{ mode: 'won' | 'lost' | null; lead: { uuid: string; number: string; title: string } | null; lostReasons: Option[] }>();
const emit = defineEmits<{ (e: 'close'): void }>();

const form = useForm({ customer_po: '', lost_reason_id: null as number | null, note: '' });
watch(
    () => props.mode,
    () => {
        form.reset();
        form.clearErrors();
    },
);
function submit() {
    if (!props.lead || !props.mode) return;
    form.post(route(props.mode === 'won' ? 'sales.crm.won' : 'sales.crm.lost', props.lead.uuid), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Dialog :open="!!mode && !!lead" @update:open="(v: boolean) => !v && emit('close')">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <component :is="mode === 'won' ? Trophy : ThumbsDown" :class="['size-5', mode === 'won' ? 'text-green-600' : 'text-red-600']" />
                    {{ mode === 'won' ? 'Won' : 'Lost' }} – {{ lead?.number }}
                </DialogTitle>
                <DialogDescription>{{ lead?.title }}</DialogDescription>
            </DialogHeader>
            <form class="space-y-3" @submit.prevent="submit">
                <template v-if="mode === 'won'">
                    <p class="text-sm text-muted-foreground">
                        Won = the customer sent the purchase order (PO) for your PI. Then make the sales order with "Create SO" – the customer and the products go along.
                    </p>
                    <label class="grid gap-1 text-sm">
                        Customer's PO number
                        <input v-model="form.customer_po" :class="fieldClass" maxlength="100" />
                    </label>
                </template>
                <label v-else class="grid gap-1 text-sm">
                    Why was it lost? <span class="text-destructive">*</span>
                    <select v-model="form.lost_reason_id" :class="selectClass" required>
                        <option :value="null" disabled>Choose…</option>
                        <option v-for="r in lostReasons" :key="r.id" :value="r.id">{{ r.name }}</option>
                    </select>
                    <InputError :message="form.errors.lost_reason_id" />
                </label>
                <label class="grid gap-1 text-sm">
                    Note
                    <textarea v-model="form.note" rows="3" :class="fieldClass" maxlength="2000"></textarea>
                </label>
                <InputError :message="(form.errors as Record<string, string>).general" />
                <DialogFooter>
                    <Button type="button" variant="outline" @click="emit('close')">Cancel</Button>
                    <Button type="submit" :disabled="form.processing" :variant="mode === 'lost' ? 'destructive' : 'default'">{{ mode === 'won' ? 'Mark as won' : 'Close as lost' }}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>

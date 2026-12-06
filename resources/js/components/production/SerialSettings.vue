<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    productUuid: string;
    serial: { tracking: boolean; source: string; prefix: string | null; digits: number | null; count: number };
    canEdit: boolean;
}>();

const form = useForm({
    serial_tracking: props.serial.tracking,
    serial_source: props.serial.source || 'scan',
    serial_prefix: props.serial.prefix ?? '',
    serial_digits: props.serial.digits as number | null,
});
const example = computed(() => {
    const d = Number(form.serial_digits) || 0;
    if (!form.serial_prefix && !d) return 'any text';
    return `${form.serial_prefix.toUpperCase()}${d ? '1'.padStart(d, '0') : '…'}`;
});
const save = () => form.put(route('production.boms.serials', props.productUuid), { preserveScroll: true });
</script>

<template>
    <div class="space-y-2">
        <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Serial numbers</h4>
        <label class="flex items-center gap-2 text-sm">
            <input v-model="form.serial_tracking" type="checkbox" class="size-4" :disabled="!canEdit" />
            This product has serial numbers <span class="text-xs text-muted-foreground">(off for accessories)</span>
        </label>
        <template v-if="form.serial_tracking">
            <div class="grid grid-cols-2 gap-2">
                <label class="grid gap-1 text-xs">
                    Entered by
                    <select v-model="form.serial_source" :disabled="!canEdit" class="h-8 rounded border border-input bg-background px-1 text-sm">
                        <option value="scan">Scanning the QR code</option>
                        <option value="aster">Aster Data (API)</option>
                    </select>
                </label>
                <label class="grid gap-1 text-xs">
                    Running number digits
                    <input
                        v-model.number="form.serial_digits"
                        type="number"
                        min="1"
                        max="20"
                        placeholder="e.g. 10"
                        :disabled="!canEdit"
                        class="h-8 rounded border border-input bg-background px-2 text-sm"
                    />
                </label>
                <label class="col-span-2 grid gap-1 text-xs">
                    Model part (prefix)
                    <input
                        v-model="form.serial_prefix"
                        type="text"
                        placeholder="e.g. AG-221-LT4-IN-"
                        :disabled="!canEdit"
                        class="h-8 rounded border border-input bg-background px-2 font-mono text-sm uppercase"
                    />
                </label>
            </div>
            <p class="text-xs text-muted-foreground">
                Example: <span class="font-mono">{{ example }}</span> · numbers are checked against this format. Both ways (scan and Aster Data) are always accepted.
            </p>
        </template>
        <p v-if="serial.count" class="text-xs text-muted-foreground">{{ serial.count }} serial number(s) recorded for this product.</p>
        <InputError :message="form.errors.serial_prefix || form.errors.serial_digits" />
        <Button v-if="canEdit" size="sm" :disabled="form.processing || !form.isDirty" @click="save">Save serial settings</Button>
    </div>
</template>

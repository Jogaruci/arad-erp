<script setup lang="ts">
import { getJson } from '@/lib/api';
import { onMounted, ref, watch } from 'vue';

export interface PickedItem {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    status: string;
    manufacturer: string | null;
    category: string | null;
}

const props = defineProps<{ assembly?: boolean; placeholder?: string; autofocus?: boolean }>();
const emit = defineEmits<{ pick: [item: PickedItem] }>();

const q = ref('');
const input = ref<HTMLInputElement | null>(null);
onMounted(() => props.autofocus && input.value?.focus());
const rows = ref<PickedItem[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        rows.value = v.trim().length >= 2 ? (await getJson<{ rows: PickedItem[] }>(route('production.items.lookup'), { q: v, assembly: props.assembly ? 1 : null })).rows : [];
    }, 250);
});
function pick(i: PickedItem) {
    emit('pick', i);
    q.value = '';
    rows.value = [];
}
</script>

<template>
    <div class="relative">
        <input
            ref="input"
            v-model="q"
            type="search"
            :placeholder="placeholder ?? 'Search item: code, name, part no., value…'"
            class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
        />
        <ul v-if="rows.length" class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border bg-background shadow-lg">
            <li v-for="i in rows" :key="i.uuid">
                <button type="button" class="w-full px-2 py-1.5 text-left text-sm hover:bg-muted" @click="pick(i)">
                    <span class="font-mono text-xs">{{ i.code }}</span> · {{ i.part_number || '—' }} · {{ i.name }}
                    <span class="text-xs text-muted-foreground"> · {{ i.manufacturer }} · {{ i.category }}</span>
                    <span v-if="i.status === 'inactive'" class="text-xs text-muted-foreground"> (inactive)</span>
                </button>
            </li>
        </ul>
    </div>
</template>

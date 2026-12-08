<script setup lang="ts">
/**
 * "ASTER DATA" with a dot: green = Aster Data contacted the ERP in the last minutes, grey = not connected.
 * Visible for everybody; asked again every minute.
 */
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

const page = usePage<SharedData>();
const status = ref(page.props.aster);
watch(
    () => page.props.aster,
    (v) => (status.value = v),
);

let timer: ReturnType<typeof setInterval> | undefined;
async function refresh() {
    try {
        const r = await fetch(route('aster-status'), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (r.ok) status.value = await r.json();
    } catch {
        /* keep the last state */
    }
}
onMounted(() => (timer = setInterval(refresh, 60_000)));
onUnmounted(() => clearInterval(timer));

const title = computed(() => {
    if (!status.value) return '';
    const seen = status.value.last_seen ? new Date(status.value.last_seen).toLocaleString('en-GB') : 'never';
    return status.value.online ? `Aster Data connected – last contact ${seen}` : `Aster Data not connected – last contact ${seen}`;
});
</script>

<template>
    <div v-if="status" class="flex items-center gap-1.5 px-2 text-[10px] font-medium uppercase tracking-wider text-muted-foreground" :title="title">
        <span :class="['inline-block size-2 shrink-0 rounded-full', status.online ? 'bg-green-500 shadow-[0_0_4px_theme(colors.green.400)]' : 'bg-gray-400']"></span>
        <span class="group-data-[collapsible=icon]:hidden">Aster Data</span>
    </div>
</template>

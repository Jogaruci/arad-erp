<script setup lang="ts">
import { relative, TIMER_CLASS, type Timer } from '@/lib/crm';
import { AlarmClock } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ timer: Timer; long?: boolean }>();
const label = computed(() => {
    if (props.timer.state === 'none' || !props.timer.due_at) return '';
    const what = props.timer.kind === 'first_response' ? 'First response' : 'Next step';
    return props.long ? `${what} ${relative(props.timer.due_at)}` : relative(props.timer.due_at);
});
</script>

<template>
    <span
        v-if="label"
        :class="['inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium', TIMER_CLASS[timer.state]]"
        :title="`${timer.kind === 'first_response' ? 'First response due' : 'Next step'}: ${timer.local}`"
    >
        <AlarmClock class="size-3" /> {{ label }}
    </span>
</template>

<script setup lang="ts">
import { Check, Copy } from 'lucide-vue-next';
import { ref } from 'vue';

/** Small copy icon next to a part number: copies without opening the row. */
const props = defineProps<{ text: string | null | undefined; title?: string }>();
const done = ref(false);

async function copy() {
    const value = (props.text ?? '').trim();
    if (!value) return;
    try {
        await navigator.clipboard.writeText(value);
    } catch {
        // http or an older browser: fallback
        const area = document.createElement('textarea');
        area.value = value;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        document.execCommand('copy');
        area.remove();
    }
    done.value = true;
    setTimeout(() => (done.value = false), 1200);
}
</script>

<template>
    <button
        v-if="text"
        type="button"
        class="ml-1 inline-flex size-5 shrink-0 items-center justify-center rounded align-middle text-muted-foreground/60 hover:bg-muted hover:text-foreground"
        :title="done ? 'Copied' : (title ?? `Copy ${text}`)"
        @click.stop.prevent="copy"
    >
        <Check v-if="done" class="size-3.5 text-primary" />
        <Copy v-else class="size-3.5" />
    </button>
</template>

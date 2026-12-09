<script setup lang="ts">
import { computed, ref } from 'vue';
import type { LinkItem } from './types';

const props = defineProps<{ link: LinkItem; faded?: boolean }>();
const failed = ref(false);
const src = computed(() => (props.link.icon && !failed.value ? route('links.icon', props.link.uuid) + `?t=${props.link.icon}` : null));
const letter = computed(() => (props.link.title.trim()[0] ?? '?').toUpperCase());
const hue = computed(() => [...(props.link.host ?? props.link.title)].reduce((h, c) => (h * 31 + c.charCodeAt(0)) % 360, 7));
const shortUrl = computed(() => props.link.url.replace(/^https?:\/\//i, '').replace(/\/$/, ''));
</script>

<template>
    <a
        :href="link.url"
        :target="link.new_tab ? '_blank' : undefined"
        :rel="link.new_tab ? 'noopener noreferrer' : undefined"
        :class="['group flex min-w-0 items-center gap-3 rounded-xl border bg-card p-3 transition hover:border-primary/50 hover:shadow-md', faded ? 'opacity-50' : '']"
        :title="link.url"
    >
        <template v-if="link.icon_mode !== 'none'">
            <img v-if="src" :src="src" alt="" class="size-9 shrink-0 rounded-lg object-contain" loading="lazy" @error="failed = true" />
            <span
                v-else
                class="flex size-9 shrink-0 items-center justify-center rounded-lg text-base font-semibold text-white"
                :style="{ backgroundColor: `hsl(${hue} 55% 45%)` }"
                >{{ letter }}</span
            >
        </template>
        <span class="min-w-0 flex-1">
            <span class="block truncate font-medium group-hover:text-primary">{{ link.title }}</span>
            <span v-if="link.show_url" class="block truncate text-[11px] text-muted-foreground">{{ shortUrl }}</span>
        </span>
        <slot />
    </a>
</template>

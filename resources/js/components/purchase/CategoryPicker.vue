<script setup lang="ts">
/**
 * Many categories of Inventory: type to search, pick one; a category with subcategories adds them all.
 * Each chosen category can be removed (×).
 */
import type { CategoryOption } from '@/lib/categories';
import { ChevronDown, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{ categories: CategoryOption[]; disabled?: boolean }>();
const model = defineModel<number[]>({ required: true });

const q = ref('');
const open = ref(false);
const byId = computed(() => new Map(props.categories.map((c) => [c.id, c])));
const chosen = computed(() =>
    model.value
        .map((id) => byId.value.get(id))
        .filter((c): c is CategoryOption => !!c)
        .sort((a, b) => a.label.localeCompare(b.label)),
);
const below = (c: CategoryOption) => props.categories.filter((x) => x.path.startsWith(c.path + '.'));
const found = computed(() => {
    const words = q.value.toLowerCase().split(/\s+/).filter(Boolean);
    return props.categories.filter((c) => words.every((w) => c.label.toLowerCase().includes(w))).slice(0, 80);
});

function add(c: CategoryOption) {
    const ids = new Set(model.value);
    ids.add(c.id);
    below(c).forEach((x) => ids.add(x.id)); // the whole branch
    model.value = [...ids];
    q.value = '';
    open.value = false;
}
function remove(id: number) {
    model.value = model.value.filter((x) => x !== id);
}
function removeAll() {
    if (confirm('Remove all categories of this vendor?')) model.value = [];
}
function close() {
    setTimeout(() => (open.value = false), 150);
}
</script>

<template>
    <div class="space-y-2">
        <div class="relative">
            <input
                v-model="q"
                type="search"
                :disabled="disabled"
                placeholder="Type a category (a main category adds all its subcategories)…"
                class="h-9 w-full rounded-md border border-input bg-background px-3 pr-8 text-sm"
                @focus="open = true"
                @input="open = true"
                @blur="close"
            />
            <ChevronDown class="pointer-events-none absolute right-2 top-2.5 size-4 text-muted-foreground" />
            <ul v-if="open && !disabled" class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border bg-popover text-sm shadow-lg">
                <li v-for="c in found" :key="c.id">
                    <button
                        type="button"
                        :class="['flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-accent', model.includes(c.id) ? 'text-muted-foreground' : '']"
                        :style="{ paddingLeft: `${0.75 + (c.depth - 1) * 0.9}rem` }"
                        @mousedown.prevent="add(c)"
                    >
                        <span class="min-w-0 flex-1 truncate">
                            <span :class="c.depth === 1 ? 'font-semibold' : ''">{{ c.name }}</span>
                            <span class="ml-1 text-xs text-muted-foreground">{{ c.section }}</span>
                        </span>
                        <span v-if="below(c).length" class="shrink-0 text-[11px] text-primary">+ {{ below(c).length }} sub</span>
                        <span v-if="model.includes(c.id)" class="shrink-0 text-[11px]">added</span>
                    </button>
                </li>
                <li v-if="!found.length" class="px-3 py-2 text-muted-foreground">No category.</li>
            </ul>
        </div>
        <div v-if="chosen.length" class="flex flex-wrap gap-1">
            <span v-for="c in chosen" :key="c.id" class="inline-flex items-center gap-1 rounded-full border bg-muted/60 py-0.5 pl-2 pr-1 text-xs" :title="c.label">
                {{ c.depth > 1 ? c.label.split(' › ').slice(-2).join(' › ') : c.label }}
                <button v-if="!disabled" type="button" class="rounded-full p-0.5 hover:bg-red-100 hover:text-red-600" title="Remove" @click="remove(c.id)">
                    <X class="size-3" />
                </button>
            </span>
            <button v-if="!disabled && chosen.length > 1" type="button" class="text-xs text-muted-foreground hover:text-red-600 hover:underline" @click="removeAll">remove all</button>
        </div>
        <p v-else class="text-xs text-muted-foreground">No categories yet.</p>
    </div>
</template>

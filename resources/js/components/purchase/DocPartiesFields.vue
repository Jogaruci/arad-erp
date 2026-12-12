<script setup lang="ts">
// Printed RFQ / PO: ATTN of the recipient (vendor) and "Ship to" with its ATTN (the person issuing the document).
// Printed as "ATTN: Name Surname", "Phone: …", "Email: …".
import type { DocPartiesForm } from '@/lib/purchase';

const props = defineProps<{ form: DocPartiesForm; disabled: boolean; options: { main: string; delivery: string } }>();
const input = 'h-8 w-full rounded-md border border-input bg-background px-2 text-sm';
function useShip(text: string) {
    // eslint-disable-next-line vue/no-mutating-props
    props.form.ship_to = text;
}
</script>

<template>
    <div class="grid gap-3 md:grid-cols-2">
        <div class="space-y-2 rounded-lg border p-3">
            <div class="text-sm font-semibold">Recipient – ATTN</div>
            <!-- eslint-disable vue/no-mutating-props -->
            <label class="grid gap-0.5 text-xs text-muted-foreground">Name<input v-model="form.attn_name" maxlength="150" :disabled="disabled" :class="input" /></label>
            <label class="grid gap-0.5 text-xs text-muted-foreground">Phone<input v-model="form.attn_phone" maxlength="60" :disabled="disabled" :class="input" /></label>
            <label class="grid gap-0.5 text-xs text-muted-foreground">Email<input v-model="form.attn_email" maxlength="150" :disabled="disabled" :class="input" /></label>
            <p class="text-xs text-muted-foreground">Filled from the vendor's primary contact; change it for this document if needed.</p>
        </div>
        <div class="space-y-2 rounded-lg border p-3">
            <div class="flex flex-wrap items-center gap-2 text-sm font-semibold">
                Ship to
                <template v-if="!disabled">
                    <button type="button" class="rounded border px-1.5 text-xs font-normal hover:bg-muted" @click="useShip(options.main)">main address</button>
                    <button type="button" class="rounded border px-1.5 text-xs font-normal hover:bg-muted" @click="useShip(options.delivery)">delivery address</button>
                </template>
            </div>
            <textarea
                v-model="form.ship_to"
                rows="4"
                maxlength="1000"
                :disabled="disabled"
                class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                title="Line 1 is printed in bold"
            ></textarea>
            <div class="text-xs font-medium">ATTN – the person issuing it</div>
            <label class="grid gap-0.5 text-xs text-muted-foreground">Name<input v-model="form.ship_attn_name" maxlength="150" :disabled="disabled" :class="input" /></label>
            <label class="grid gap-0.5 text-xs text-muted-foreground">Phone<input v-model="form.ship_attn_phone" maxlength="60" :disabled="disabled" :class="input" /></label>
            <label class="grid gap-0.5 text-xs text-muted-foreground">Email<input v-model="form.ship_attn_email" maxlength="150" :disabled="disabled" :class="input" /></label>
            <!-- eslint-enable vue/no-mutating-props -->
        </div>
    </div>
</template>

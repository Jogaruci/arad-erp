<script setup lang="ts">
/**
 * Number field for prices, amounts and quantities: up to 6 decimals (or "decimals"), "." as separator.
 * Accepts "0.2", "0.000008", ".01" (becomes 0.01) and "1,5" (becomes 1.5).
 * By default the value stays a string, so no digits are lost by rounding in the browser;
 * with "number" it is a number like a type="number" field ('' when empty).
 */
import { ref, watch } from 'vue';

defineOptions({ inheritAttrs: true });
const props = withDefaults(
    defineProps<{ modelValue: string | number | null | undefined; decimals?: number; negative?: boolean; number?: boolean }>(),
    { decimals: 6, negative: false, number: false },
);
const emit = defineEmits<{ 'update:modelValue': [value: string | number] }>();

const asText = (v: string | number | null | undefined) => (v === null || v === undefined ? '' : String(v));
// what is typed ("0." while typing 0.5) – kept while it means the same value as the model
const text = ref(asText(props.modelValue));
watch(
    () => props.modelValue,
    (v) => {
        const same = props.number ? (v === '' || v === null || v === undefined ? text.value === '' : Number(text.value) === Number(v) && text.value !== '') : asText(v) === text.value;
        if (!same) text.value = asText(v);
    },
);

function clean(raw: string): string {
    let s = raw.replace(/,/g, '.').replace(/\s/g, '');
    const minus = props.negative && s.startsWith('-');
    s = s.replace(/[^0-9.]/g, '');
    const dot = s.indexOf('.');
    if (dot >= 0) s = s.slice(0, dot + 1) + s.slice(dot + 1).replace(/\./g, '').slice(0, props.decimals);
    return (minus ? '-' : '') + s;
}
function send(v: string) {
    text.value = v;
    if (!props.number) emit('update:modelValue', v);
    else emit('update:modelValue', v === '' || v === '-' || v === '.' || v === '-.' ? '' : Number(v));
}
function onInput(e: Event) {
    const el = e.target as HTMLInputElement;
    const v = clean(el.value);
    if (v !== el.value) el.value = v;
    send(v);
}
function onBlur(e: Event) {
    const el = e.target as HTMLInputElement;
    let v = clean(el.value);
    const minus = v.startsWith('-') ? '-' : '';
    v = v.replace('-', '');
    if (v.startsWith('.')) v = '0' + v; // .01 -> 0.01
    if (v.endsWith('.')) v = v.slice(0, -1);
    if (/^0\d/.test(v)) v = v.replace(/^0+(?=\d)/, ''); // 007 -> 7
    v = v === '' ? '' : minus + v;
    if (v !== el.value) el.value = v;
    send(v);
}
</script>

<template>
    <input type="text" inputmode="decimal" autocomplete="off" :value="text" @input="onInput" @blur="onBlur" />
</template>

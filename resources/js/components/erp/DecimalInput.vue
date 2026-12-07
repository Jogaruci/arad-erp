<script setup lang="ts">
/**
 * Number field for prices and amounts: up to 6 decimals, "." as separator.
 * Accepts "0.2", "0.000008", ".01" (becomes 0.01) and "1,5" (becomes 1.5).
 * The value stays a string, so no digits are lost by rounding in the browser.
 */
defineOptions({ inheritAttrs: true });
const props = withDefaults(defineProps<{ modelValue: string | number | null | undefined; decimals?: number; negative?: boolean }>(), {
    decimals: 6,
    negative: false,
});
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

function clean(raw: string): string {
    let s = raw.replace(/,/g, '.').replace(/\s/g, '');
    const minus = props.negative && s.startsWith('-');
    s = s.replace(/[^0-9.]/g, '');
    const dot = s.indexOf('.');
    if (dot >= 0) s = s.slice(0, dot + 1) + s.slice(dot + 1).replace(/\./g, '').slice(0, props.decimals);
    return (minus ? '-' : '') + s;
}
function onInput(e: Event) {
    const el = e.target as HTMLInputElement;
    const v = clean(el.value);
    if (v !== el.value) el.value = v;
    emit('update:modelValue', v);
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
    emit('update:modelValue', v);
}
</script>

<template>
    <input
        type="text"
        inputmode="decimal"
        autocomplete="off"
        :value="modelValue === null || modelValue === undefined ? '' : String(modelValue)"
        @input="onInput"
        @blur="onBlur"
    />
</template>

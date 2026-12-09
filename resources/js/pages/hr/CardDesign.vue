<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { MM_PX_600DPI, pictureFile } from '@/lib/cards';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    Barcode,
    Copy,
    Download,
    Image as ImageIcon,
    ImageOff,
    QrCode,
    Save,
    Smile,
    Square,
    Trash2,
    Type,
    Upload,
    UserRound,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

type Side = 'front' | 'back';
interface El {
    id: string;
    type: 'text' | 'icon' | 'qr' | 'photo' | 'logo' | 'barcode' | 'rect';
    x: number;
    y: number;
    w: number;
    h: number;
    when?: string;
    [k: string]: any;
}
interface Settings {
    company: string;
    address: string;
    website: string;
    phone: string;
    email: string;
    valid_years: number;
    qr: { mode: 'vcard' | 'text'; text: string };
    front: { bg_color: string; elements: El[] };
    back: { bg_color: string; elements: El[] };
}

const props = defineProps<{
    design: {
        uuid: string;
        kind: 'id_card' | 'business_card';
        name: string;
        is_default: boolean;
        width_mm: number;
        height_mm: number;
        version: number;
        settings: Settings;
        front_bg: string | null;
        back_bg: string | null;
    };
    kinds: Record<string, string>;
    placeholders: Record<string, string>;
    icons: string[];
    sample: { uuid: string | null; name: string | null; photo: boolean; data: Record<string, string> };
    qr: string[];
    logo: string | null;
    employees: { uuid: string; code: string | null; name: string }[];
}>();

const page = usePage();
const breadcrumbs = computed(() => [
    { title: 'HR', href: '/hr' },
    { title: 'ID & business cards', href: '/hr/cards' },
    { title: form.name || props.design.name, href: '' },
]);

const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v));
const blankSide = () => ({ bg_color: '#ffffff', elements: [] as El[] });
const initial = () => {
    const s = clone(props.design.settings) as Settings;
    s.front = s.front ?? blankSide();
    s.back = s.back ?? blankSide();
    s.qr = s.qr ?? { mode: 'vcard', text: '' };
    return { name: props.design.name, is_default: props.design.is_default, width_mm: props.design.width_mm, height_mm: props.design.height_mm, settings: s };
};
const form = reactive(initial());
const saved = ref(JSON.stringify(form));
const dirty = computed(() => JSON.stringify(form) !== saved.value);
const version = ref(props.design.version);
watch(
    () => props.design.version,
    (v) => (version.value = v),
);

const side = ref<Side>('front');
const els = computed(() => form.settings[side.value].elements);
const selectedId = ref<string | null>(null);
const sel = computed(() => els.value.find((e) => e.id === selectedId.value) ?? null);
watch(side, () => (selectedId.value = null));

// ---------------------------------------------------------------- data for the preview
const data = computed<Record<string, string>>(() => ({
    ...props.sample.data,
    company: form.settings.company,
    address: form.settings.address,
    website: form.settings.website,
    company_phone: form.settings.phone,
    company_email: form.settings.email,
}));

/** Same rules as the server (CardDesign::fill): null = all placeholders empty → element not printed. */
const fill = (text: string, d: Record<string, string>): string | null => {
    let found = 0;
    let filled = 0;
    const out = text.replace(/\{([a-z_]+)\}/g, (m, k) => {
        if (!(k in d)) return m;
        found++;
        const v = String(d[k] ?? '').trim();
        if (v !== '') filled++;
        return v;
    });
    if (found > 0 && filled === 0) return null;
    const sep = '(?:\\s+[·|•–-]\\s+|\\s*,\\s+)';
    const lines: string[] = [];
    for (let line of out.split('\n')) {
        line = line.replace(new RegExp(`^(?:${sep})+|(?:${sep})+$`, 'gu'), '');
        line = line.replace(new RegExp(`(${sep})(?:${sep})+`, 'gu'), '$1');
        line = line
            .trim()
            .replace(/^[·|•,–-]\s*|\s*[·|•,–-]$/gu, '')
            .trim();
        if (line !== '' || found === 0) lines.push(line);
    }
    return lines.join('\n');
};
const visible = (el: El) => !el.when || String(data.value[el.when] ?? '').trim() !== '';

// ---------------------------------------------------------------- text layout (mirrors the PDF renderer)
const PT = 25.4 / 72; // mm per point
const fontTick = ref(0);
const ctx = document.createElement('canvas').getContext('2d')!;
const WEIGHT: Record<string, number> = { light: 300, regular: 400, medium: 500, bold: 700 };
const cssWeight = (el: El) => (el.font === 'helvetica' ? (['medium', 'bold'].includes(el.weight) ? 700 : 400) : WEIGHT[el.weight] ?? 400);
const cssFamily = (el: El) => (el.font === 'helvetica' ? 'Helvetica, Arial, sans-serif' : 'CardPoppins, sans-serif');
const measure = (el: El, text: string, size: number, spacing: number) => {
    ctx.font = `${cssWeight(el)} 100px ${cssFamily(el)}`;
    return (ctx.measureText(text).width / 100) * size * PT + spacing * PT * Math.max(0, [...text].length - 1);
};
const wrap = (el: El, text: string, size: number, spacing: number) => {
    const out: string[] = [];
    for (const para of text.split('\n')) {
        let line = '';
        for (const word of para.trim().split(/ +/)) {
            const t = line === '' ? word : `${line} ${word}`;
            if (line !== '' && measure(el, t, size, spacing) > el.w + 0.004) {
                out.push(line);
                line = word;
            } else line = t;
        }
        out.push(line);
    }
    return out;
};
const textLayout = (el: El) => {
    void fontTick.value;
    let text = fill(String(el.text ?? ''), data.value);
    if (text === null || text.trim() === '') return null;
    if (el.upper) text = text.toUpperCase();
    const base = Number(el.size) || 8;
    let size = base;
    let spacing = Number(el.spacing) || 0;
    let lines = wrap(el, text, size, spacing);
    const lh = Number(el.line_height) || 1.25;
    if (el.fit) {
        while (size > 3) {
            spacing = ((Number(el.spacing) || 0) * size) / base;
            lines = wrap(el, text, size, spacing);
            const widest = Math.max(...lines.map((l) => measure(el, l, size, spacing)));
            if (widest <= el.w + 0.004 && lines.length * size * PT * lh <= el.h + 0.5 * PT) break;
            size -= 0.25;
        }
    }
    return { lines, size, spacing, lh };
};

// ---------------------------------------------------------------- canvas
const zoom = ref(props.design.kind === 'id_card' ? 6 : 7);
const px = (mm: number) => `${mm * zoom.value}px`;
const showSafe = ref(true);
const bgUrl = (s: Side) => {
    const f = s === 'front' ? props.design.front_bg : props.design.back_bg;
    return f ? route('hr.cards.bg', [props.design.uuid, s]) + `?t=${f}` : null;
};
const qrSize = computed(() => props.qr.length);
const qrPath = computed(() =>
    props.qr
        .map((row, y) =>
            row
                .split('')
                .map((c, x) => (c === '1' ? `M${x} ${y}h1v1h-1z` : ''))
                .join(''),
        )
        .join(''),
);
const barcodeStyle = (el: El) => ({
    background: `repeating-linear-gradient(90deg, ${el.color} 0 2px, transparent 2px 3px, ${el.color} 3px 4px, transparent 4px 7px, ${el.color} 7px 10px, transparent 10px 12px)`,
});
const iconStyle = (el: El) => ({
    backgroundColor: el.color,
    maskImage: `url(/cards/icons/${el.icon}.svg)`,
    WebkitMaskImage: `url(/cards/icons/${el.icon}.svg)`,
    maskSize: '100% 100%',
    WebkitMaskSize: '100% 100%',
});
const shapeRadius = (el: El) =>
    el.type === 'photo'
        ? el.shape === 'circle'
            ? '50%'
            : el.shape === 'round'
              ? px(el.radius ?? 0)
              : '0'
        : el.shape === 'ellipse'
          ? '50%'
          : px(el.radius ?? 0);

// drag and resize
let drag: { id: string; mode: 'move' | 'size'; sx: number; sy: number; ox: number; oy: number; ow: number; oh: number } | null = null;
const r1 = (v: number) => Math.round(v * 10) / 10;
const down = (ev: PointerEvent, el: El, mode: 'move' | 'size') => {
    ev.preventDefault();
    ev.stopPropagation();
    selectedId.value = el.id;
    drag = { id: el.id, mode, sx: ev.clientX, sy: ev.clientY, ox: el.x, oy: el.y, ow: el.w, oh: el.h };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up, { once: true });
};
const move = (ev: PointerEvent) => {
    if (!drag) return;
    const el = els.value.find((e) => e.id === drag!.id);
    if (!el) return;
    const dx = (ev.clientX - drag.sx) / zoom.value;
    const dy = (ev.clientY - drag.sy) / zoom.value;
    if (drag.mode === 'move') {
        el.x = r1(drag.ox + dx);
        el.y = r1(drag.oy + dy);
    } else {
        el.w = Math.max(0.5, r1(drag.ow + dx));
        el.h = Math.max(0.3, r1(drag.oh + dy));
        if (['qr', 'icon'].includes(el.type)) el.h = el.w;
    }
};
const up = () => {
    drag = null;
    window.removeEventListener('pointermove', move);
};
const onKey = (ev: KeyboardEvent) => {
    const t = ev.target as HTMLElement | null;
    if (!sel.value || (t && t.closest('input, textarea, select, [contenteditable]'))) return;
    const step = ev.shiftKey ? 1 : 0.1;
    const m: Record<string, [number, number]> = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
    if (m[ev.key]) {
        ev.preventDefault();
        sel.value.x = r1(sel.value.x + m[ev.key][0]);
        sel.value.y = r1(sel.value.y + m[ev.key][1]);
    } else if (ev.key === 'Delete') {
        ev.preventDefault();
        removeEl();
    } else if (ev.key === 'Escape') selectedId.value = null;
};
const beforeUnload = (ev: BeforeUnloadEvent) => {
    if (dirty.value) ev.preventDefault();
};
let offNavigate: (() => void) | null = null;
onMounted(() => {
    window.addEventListener('keydown', onKey);
    window.addEventListener('beforeunload', beforeUnload);
    offNavigate = router.on('before', (ev) => {
        const visit = ev.detail.visit;
        if (visit.method !== 'get' || visit.url.pathname === window.location.pathname) return;
        if (dirty.value && !confirm('The design has unsaved changes. Leave without saving?')) ev.preventDefault();
    });
    Promise.all(['300', '400', '500', '700'].map((w) => document.fonts.load(`${w} 20px CardPoppins`))).finally(() => fontTick.value++);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    window.removeEventListener('beforeunload', beforeUnload);
    window.removeEventListener('pointermove', move);
    offNavigate?.();
});

// ---------------------------------------------------------------- elements
const uid = () => 'el' + Math.random().toString(36).slice(2, 8);
const ink = '#0f172a';
const factories: Record<El['type'], () => Partial<El>> = {
    text: () => ({ w: 40, h: 5, text: '{name}', font: 'poppins', weight: 'regular', size: 8, color: ink, align: 'left', upper: false, line_height: 1.25, fit: true, spacing: 0 }),
    icon: () => ({ w: 3, h: 3, icon: 'phone', color: '#0e7c86' }),
    qr: () => ({ w: 18, h: 18, color: ink, fill: null }),
    photo: () => ({ w: 20, h: 25, shape: 'rect', radius: 2, stroke: null, stroke_width: 0 }),
    logo: () => ({ w: 20, h: 8, align: 'center' }),
    barcode: () => ({ w: 30, h: 7, text: '{code}', color: '#000000' }),
    rect: () => ({ w: 20, h: 4, fill: '#0e7c86', stroke: null, stroke_width: 0, radius: 0, shape: 'rect' }),
};
const addEl = (type: El['type']) => {
    const el = { id: uid(), type, x: 4, y: 4, ...factories[type]() } as El;
    els.value.push(el);
    selectedId.value = el.id;
};
const removeEl = () => {
    const i = els.value.findIndex((e) => e.id === selectedId.value);
    if (i >= 0) els.value.splice(i, 1);
    selectedId.value = null;
};
const duplicateEl = () => {
    if (!sel.value) return;
    const el = { ...clone(sel.value), id: uid(), x: r1(sel.value.x + 2), y: r1(sel.value.y + 2) };
    els.value.push(el);
    selectedId.value = el.id;
};
const order = (dir: -1 | 1) => {
    const list = els.value;
    const i = list.findIndex((e) => e.id === selectedId.value);
    const j = i + dir;
    if (i < 0 || j < 0 || j >= list.length) return;
    [list[i], list[j]] = [list[j], list[i]];
};
const insertPlaceholder = (k: string) => {
    if (sel.value && ['text', 'barcode'].includes(sel.value.type)) sel.value.text = `${sel.value.text ?? ''}{${k}}`;
};
const label = (el: El) => {
    if (el.type === 'text' || el.type === 'barcode') return String(el.text || '(empty)').replace(/\n/g, ' ⏎ ');
    if (el.type === 'icon') return `icon: ${el.icon}`;
    return { qr: 'QR code', photo: 'Photo', logo: 'Company logo', rect: el.shape === 'ellipse' ? 'Ellipse' : 'Box / line' }[el.type as string] ?? el.type;
};
const typeIcon = { text: Type, icon: Smile, qr: QrCode, photo: UserRound, logo: ImageIcon, barcode: Barcode, rect: Square } as const;

// ---------------------------------------------------------------- background
const bgInput = ref<HTMLInputElement | null>(null);
const bgBusy = ref(false);
const bgError = ref('');
const bgPx = computed(() => ({ w: Math.round(form.width_mm * MM_PX_600DPI), h: Math.round(form.height_mm * MM_PX_600DPI) }));
const uploadBg = async (ev: Event) => {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    bgError.value = '';
    bgBusy.value = true;
    try {
        const pic = await pictureFile(file, bgPx.value.w, bgPx.value.h);
        router.post(route('hr.cards.bg.store', [props.design.uuid, side.value]), { file: pic }, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onError: (e) => (bgError.value = Object.values(e).join(' ')),
            onFinish: () => (bgBusy.value = false),
        });
    } catch (e) {
        bgBusy.value = false;
        bgError.value = (e as Error).message;
    }
};
const removeBg = () => {
    if (confirm(`Remove the ${side.value} background?`))
        router.delete(route('hr.cards.bg.destroy', [props.design.uuid, side.value]), { preserveScroll: true, preserveState: true });
};

// ---------------------------------------------------------------- save, sample, test print
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>);
const saving = ref(false);
const save = () => {
    saving.value = true;
    const snapshot = JSON.stringify(form);
    router.put(
        route('hr.cards.update', props.design.uuid),
        { ...clone(form), version: version.value },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => (saved.value = snapshot),
            onFinish: () => (saving.value = false),
        },
    );
};
const sampleUuid = ref(props.sample.uuid ?? '');
watch(sampleUuid, (v) => router.get(route('hr.cards.edit', props.design.uuid), { employee: v }, { preserveState: true, preserveScroll: true, only: ['sample', 'qr'], replace: true }));
const testUrl = computed(() => (props.sample.uuid ? route('hr.cards.print', { design: props.design.uuid, 'ids[]': props.sample.uuid }) : null));
const resetSize = () => {
    const def = props.design.kind === 'id_card' ? [54, 85.6] : [88.9, 50.8];
    form.width_mm = def[0];
    form.height_mm = def[1];
};
const rotate = () => ([form.width_mm, form.height_mm] = [form.height_mm, form.width_mm]);

const inp = 'mt-0.5 h-8 w-full rounded-md border border-input bg-background px-2 text-sm';
const num = (v: unknown, d = 0) => (v !== '' && Number.isFinite(Number(v)) ? Number(v) : d);
const setBox = (k: string, value: string) => {
    if (!sel.value) return;
    sel.value[k] = num(value, sel.value[k]);
    if (['qr', 'icon'].includes(sel.value.type) && k === 'w') sel.value.h = sel.value.w;
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`${kinds[design.kind]} design`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <!-- top bar -->
            <div class="flex flex-wrap items-end gap-3 rounded-xl border p-3">
                <Button variant="ghost" size="sm" as-child>
                    <Link :href="route('hr.cards.index')"><ArrowLeft /> Back</Link>
                </Button>
                <label class="text-xs text-muted-foreground"
                    >{{ kinds[design.kind] }} – design name<input v-model="form.name" maxlength="100" :class="[inp, 'w-64 text-foreground']"
                /></label>
                <label class="text-xs text-muted-foreground"
                    >Width (mm)<input v-model.number="form.width_mm" type="number" step="0.1" min="20" max="300" :class="[inp, 'w-24 text-foreground']"
                /></label>
                <label class="text-xs text-muted-foreground"
                    >Height (mm)<input v-model.number="form.height_mm" type="number" step="0.1" min="20" max="300" :class="[inp, 'w-24 text-foreground']"
                /></label>
                <div class="flex gap-1 pb-0.5">
                    <Button size="sm" variant="outline" title="Swap width and height (portrait / landscape)" @click="rotate">⇄</Button>
                    <Button size="sm" variant="outline" :title="design.kind === 'id_card' ? 'ID card 54 × 85.6 mm' : 'Business card 88.9 × 50.8 mm (3.5 × 2 in)'" @click="resetSize"
                        >Standard</Button
                    >
                </div>
                <label class="flex items-center gap-2 pb-2 text-sm"><input v-model="form.is_default" type="checkbox" class="size-4" /> Default design</label>
                <div class="ml-auto flex flex-wrap items-end gap-2">
                    <label class="text-xs text-muted-foreground"
                        >Preview with
                        <select v-model="sampleUuid" :class="[toolbarSelectClass, 'mt-0.5 block w-52 text-foreground']">
                            <option v-for="e in employees" :key="e.uuid" :value="e.uuid">{{ e.name }}{{ e.code ? ` (${e.code})` : '' }}</option>
                        </select>
                    </label>
                    <Button v-if="testUrl" variant="outline" as-child :title="dirty ? 'Save first – the PDF uses the saved design' : 'PDF of this employee'">
                        <a :href="testUrl"><Download /> Test PDF</a>
                    </Button>
                    <Button :disabled="saving || !form.name.trim()" @click="save"><Save /> {{ saving ? 'Saving…' : dirty ? 'Save *' : 'Saved' }}</Button>
                </div>
                <p v-for="(e, k) in errors" :key="k" class="w-full text-sm text-destructive">{{ e }}</p>
            </div>

            <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_380px]">
                <!-- canvas -->
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <div class="flex rounded-md border bg-background p-0.5 text-sm">
                            <button
                                v-for="s in ['front', 'back'] as Side[]"
                                :key="s"
                                type="button"
                                :class="['rounded px-4 py-1 capitalize', side === s ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted']"
                                @click="side = s"
                            >
                                {{ s }}
                            </button>
                        </div>
                        <span class="text-xs text-muted-foreground">Add:</span>
                        <Button v-for="(ic, t) in typeIcon" :key="t" size="sm" variant="outline" :title="`Add ${t}`" @click="addEl(t as El['type'])">
                            <component :is="ic" /> <span class="capitalize">{{ t === 'rect' ? 'box' : t }}</span>
                        </Button>
                        <div class="ml-auto flex items-center gap-2 text-xs text-muted-foreground">
                            <label class="flex items-center gap-1"><input v-model="showSafe" type="checkbox" class="size-3.5" /> 3 mm margin</label>
                            <label class="flex items-center gap-1"
                                >Zoom
                                <select v-model.number="zoom" :class="[toolbarSelectClass, 'h-7 w-20']">
                                    <option v-for="z in [4, 5, 6, 7, 8, 10, 12]" :key="z" :value="z">{{ Math.round((z / 3.78) * 100) }}%</option>
                                </select>
                            </label>
                        </div>
                    </div>

                    <div class="overflow-auto rounded-xl border bg-[repeating-conic-gradient(#e5e7eb_0_25%,#f8fafc_0_50%)] bg-[length:16px_16px] p-6">
                        <div
                            class="relative mx-auto select-none overflow-hidden shadow-lg ring-1 ring-black/10"
                            :style="{ width: px(form.width_mm), height: px(form.height_mm), backgroundColor: form.settings[side].bg_color }"
                            @pointerdown="selectedId = null"
                        >
                            <img v-if="bgUrl(side)" :src="bgUrl(side)!" class="pointer-events-none absolute inset-0 size-full" alt="" draggable="false" />
                            <div
                                v-if="showSafe"
                                class="pointer-events-none absolute border border-dashed border-sky-400/60"
                                :style="{ left: px(3), top: px(3), right: px(3), bottom: px(3) }"
                            />

                            <template v-for="el in els" :key="el.id">
                                <div
                                    :class="[
                                        'absolute cursor-move',
                                        selectedId === el.id ? 'outline outline-1 outline-sky-500' : 'hover:outline hover:outline-1 hover:outline-sky-300',
                                        !visible(el) ? 'opacity-25' : '',
                                    ]"
                                    :style="{ left: px(el.x), top: px(el.y), width: px(el.w), height: px(el.h) }"
                                    :title="!visible(el) ? `Not printed for this employee: “${placeholders[el.when!]}” is empty` : ''"
                                    @pointerdown="down($event, el, 'move')"
                                >
                                    <!-- text -->
                                    <template v-if="el.type === 'text'">
                                        <template v-for="(lay, li) in [textLayout(el)]" :key="li">
                                            <template v-if="lay">
                                                <div
                                                    v-for="(line, i) in lay.lines"
                                                    :key="i"
                                                    class="absolute left-0 right-0 whitespace-pre"
                                                    :style="{
                                                        top: px(i * lay.size * PT * lay.lh),
                                                        height: px(lay.size * PT * lay.lh),
                                                        lineHeight: px(lay.size * PT * lay.lh),
                                                        fontSize: px(lay.size * PT),
                                                        fontFamily: cssFamily(el),
                                                        fontWeight: cssWeight(el),
                                                        color: el.color,
                                                        textAlign: el.align,
                                                        letterSpacing: px(lay.spacing * PT),
                                                    }"
                                                >
                                                    {{ line }}
                                                </div>
                                            </template>
                                            <div v-else class="flex size-full items-center justify-center text-[10px] italic text-muted-foreground">(empty)</div>
                                        </template>
                                    </template>
                                    <div v-else-if="el.type === 'icon'" class="size-full" :style="iconStyle(el)" />
                                    <svg
                                        v-else-if="el.type === 'qr'"
                                        :viewBox="el.fill ? `-4 -4 ${qrSize + 8} ${qrSize + 8}` : `0 0 ${qrSize} ${qrSize}`"
                                        :style="{ width: px(Math.min(el.w, el.h)), height: px(Math.min(el.w, el.h)) }"
                                        shape-rendering="crispEdges"
                                    >
                                        <rect v-if="el.fill" x="-4" y="-4" :width="qrSize + 8" :height="qrSize + 8" :fill="el.fill" />
                                        <path :d="qrPath" :fill="el.color" />
                                    </svg>
                                    <div
                                        v-else-if="el.type === 'photo'"
                                        class="size-full overflow-hidden bg-slate-200"
                                        :style="{
                                            borderRadius: shapeRadius(el),
                                            outline: el.stroke && el.stroke_width ? `${px(el.stroke_width)} solid ${el.stroke}` : 'none',
                                            outlineOffset: el.stroke_width ? px(-el.stroke_width / 2) : '0',
                                        }"
                                    >
                                        <img
                                            v-if="sample.photo && sample.uuid"
                                            :src="route('hr.cards.photo', sample.uuid)"
                                            class="pointer-events-none size-full object-cover"
                                            alt=""
                                            draggable="false"
                                        />
                                        <UserRound v-else class="size-full p-[15%] text-slate-400" />
                                    </div>
                                    <img
                                        v-else-if="el.type === 'logo' && logo"
                                        :src="logo"
                                        class="pointer-events-none size-full object-contain"
                                        :style="{ objectPosition: el.align === 'left' ? 'left center' : el.align === 'right' ? 'right center' : 'center' }"
                                        alt=""
                                        draggable="false"
                                    />
                                    <div v-else-if="el.type === 'logo'" class="flex size-full items-center justify-center border border-dashed text-[9px] text-muted-foreground">
                                        no logo in company settings
                                    </div>
                                    <div v-else-if="el.type === 'barcode'" class="size-full" :style="barcodeStyle(el)" />
                                    <div
                                        v-else-if="el.type === 'rect'"
                                        class="size-full"
                                        :style="{
                                            backgroundColor: el.fill ?? 'transparent',
                                            borderRadius: shapeRadius(el),
                                            outline: el.stroke && el.stroke_width ? `${px(el.stroke_width)} solid ${el.stroke}` : 'none',
                                            outlineOffset: el.stroke_width ? px(-el.stroke_width / 2) : '0',
                                        }"
                                    />
                                    <div
                                        v-if="selectedId === el.id"
                                        class="absolute -bottom-1.5 -right-1.5 size-3 cursor-nwse-resize rounded-sm border border-white bg-sky-500"
                                        @pointerdown="down($event, el, 'size')"
                                    />
                                </div>
                            </template>
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Drag to move, the blue corner to resize. Arrow keys move the selected element by 0.1 mm (with Shift 1 mm), Delete removes it. Faded elements are
                        not printed for this employee (their data is empty). The QR code preview changes after saving.
                    </p>
                </div>

                <!-- panel -->
                <div class="space-y-3">
                    <!-- selected element -->
                    <section v-if="sel" class="rounded-xl border border-sky-300 p-3">
                        <div class="mb-2 flex items-center gap-1">
                            <component :is="typeIcon[sel.type]" class="size-4 text-sky-600" />
                            <h3 class="text-sm font-semibold capitalize">{{ sel.type === 'rect' ? 'Box' : sel.type }}</h3>
                            <div class="ml-auto flex gap-0.5">
                                <Button size="icon" variant="ghost" class="size-7" title="Bring forward" @click="order(1)"><ArrowUp /></Button>
                                <Button size="icon" variant="ghost" class="size-7" title="Send backward" @click="order(-1)"><ArrowDown /></Button>
                                <Button size="icon" variant="ghost" class="size-7" title="Duplicate" @click="duplicateEl"><Copy /></Button>
                                <Button size="icon" variant="ghost" class="size-7 text-destructive" title="Delete" @click="removeEl"><Trash2 /></Button>
                            </div>
                        </div>
                        <div class="grid grid-cols-4 gap-2">
                            <label v-for="k in ['x', 'y', 'w', 'h']" :key="k" class="text-xs text-muted-foreground"
                                >{{ k.toUpperCase() }} mm
                                <input
                                    :value="sel[k]"
                                    type="number"
                                    step="0.1"
                                    :class="inp"
                                    @input="setBox(k, ($event.target as HTMLInputElement).value)"
                            /></label>
                        </div>

                        <template v-if="sel.type === 'text'">
                            <label class="mt-2 block text-xs text-muted-foreground"
                                >Text (placeholders in braces, Enter = new line)
                                <textarea v-model="sel.text" rows="2" :class="[inp, 'h-auto py-1 font-mono text-xs']" />
                            </label>
                            <div class="mt-2 grid grid-cols-3 gap-2">
                                <label class="text-xs text-muted-foreground"
                                    >Font
                                    <select v-model="sel.font" :class="inp">
                                        <option value="poppins">Poppins</option>
                                        <option value="helvetica">Helvetica</option>
                                    </select>
                                </label>
                                <label class="text-xs text-muted-foreground"
                                    >Weight
                                    <select v-model="sel.weight" :class="inp">
                                        <option v-for="w in ['light', 'regular', 'medium', 'bold']" :key="w" :value="w">{{ w }}</option>
                                    </select>
                                </label>
                                <label class="text-xs text-muted-foreground">Size (pt)<input v-model.number="sel.size" type="number" step="0.5" min="3" max="72" :class="inp" /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Align
                                    <select v-model="sel.align" :class="inp">
                                        <option value="left">left</option>
                                        <option value="center">center</option>
                                        <option value="right">right</option>
                                    </select>
                                </label>
                                <label class="text-xs text-muted-foreground"
                                    >Line height<input v-model.number="sel.line_height" type="number" step="0.05" min="0.8" max="3" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Letter spacing<input v-model.number="sel.spacing" type="number" step="0.1" min="-2" max="10" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground">Colour<input v-model="sel.color" type="color" :class="[inp, 'p-0.5']" /></label>
                                <label class="col-span-2 flex items-center gap-2 pt-4 text-xs"><input v-model="sel.upper" type="checkbox" class="size-3.5" /> CAPITALS</label>
                            </div>
                            <label class="mt-2 flex items-center gap-2 text-xs"
                                ><input v-model="sel.fit" type="checkbox" class="size-3.5" /> Make the text smaller when it does not fit the box (long names)</label
                            >
                        </template>

                        <template v-else-if="sel.type === 'icon'">
                            <div class="mt-2 flex flex-wrap gap-1">
                                <button
                                    v-for="ic in icons"
                                    :key="ic"
                                    type="button"
                                    :class="['rounded border p-1.5', sel.icon === ic ? 'border-sky-500 bg-sky-50' : 'hover:bg-muted']"
                                    :title="ic"
                                    @click="sel.icon = ic"
                                >
                                    <span class="block size-5" :style="iconStyle({ ...sel, icon: ic, color: '#334155' } as El)" />
                                </button>
                            </div>
                            <label class="mt-2 block w-24 text-xs text-muted-foreground">Colour<input v-model="sel.color" type="color" :class="[inp, 'p-0.5']" /></label>
                        </template>

                        <template v-else-if="sel.type === 'qr'">
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <label class="text-xs text-muted-foreground">Colour<input v-model="sel.color" type="color" :class="[inp, 'p-0.5']" /></label>
                                <label class="text-xs text-muted-foreground"
                                    >White frame
                                    <select v-model="sel.fill" :class="inp">
                                        <option :value="null">none (light background)</option>
                                        <option value="#ffffff">white frame</option>
                                    </select>
                                </label>
                            </div>
                            <p class="mt-1 text-xs text-muted-foreground">Content: see “QR code” in Card data below. Keep at least 18 mm for a vCard.</p>
                        </template>

                        <template v-else-if="sel.type === 'photo'">
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <label class="text-xs text-muted-foreground"
                                    >Shape
                                    <select v-model="sel.shape" :class="inp">
                                        <option value="rect">rectangle</option>
                                        <option value="round">rounded corners</option>
                                        <option value="circle">circle / oval</option>
                                    </select>
                                </label>
                                <label v-if="sel.shape === 'round'" class="text-xs text-muted-foreground"
                                    >Corner (mm)<input v-model.number="sel.radius" type="number" step="0.5" min="0" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Frame (mm)<input v-model.number="sel.stroke_width" type="number" step="0.1" min="0" max="5" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Frame colour<input :value="sel.stroke ?? '#ffffff'" type="color" :class="[inp, 'p-0.5']" @input="sel.stroke = ($event.target as HTMLInputElement).value"
                                /></label>
                            </div>
                            <p class="mt-1 text-xs text-muted-foreground">The official photo from HR is printed (not the picture the employee chose), cut to fill the box.</p>
                        </template>

                        <template v-else-if="sel.type === 'logo'">
                            <label class="mt-2 block text-xs text-muted-foreground"
                                >Align in the box
                                <select v-model="sel.align" :class="inp">
                                    <option value="left">left</option>
                                    <option value="center">center</option>
                                    <option value="right">right</option>
                                </select>
                            </label>
                            <p class="mt-1 text-xs text-muted-foreground">The logo from Administration → Company. For a white logo on a dark side, put it into the background picture.</p>
                        </template>

                        <template v-else-if="sel.type === 'barcode'">
                            <label class="mt-2 block text-xs text-muted-foreground">Content<input v-model="sel.text" :class="[inp, 'font-mono']" /></label>
                            <label class="mt-2 block w-24 text-xs text-muted-foreground">Colour<input v-model="sel.color" type="color" :class="[inp, 'p-0.5']" /></label>
                            <p class="mt-1 text-xs text-muted-foreground">Code 128 – the preview shows only stripes, the PDF has the real barcode.</p>
                        </template>

                        <template v-else-if="sel.type === 'rect'">
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <label class="text-xs text-muted-foreground"
                                    >Shape
                                    <select v-model="sel.shape" :class="inp">
                                        <option value="rect">box / line</option>
                                        <option value="ellipse">ellipse</option>
                                    </select>
                                </label>
                                <label class="text-xs text-muted-foreground"
                                    >Corner (mm)<input v-model.number="sel.radius" type="number" step="0.5" min="0" :disabled="sel.shape === 'ellipse'" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Fill
                                    <div class="flex items-center gap-1">
                                        <input :value="sel.fill ?? '#ffffff'" type="color" :class="[inp, 'p-0.5']" @input="sel.fill = ($event.target as HTMLInputElement).value" />
                                        <button type="button" class="text-[11px] underline" @click="sel.fill = null">none</button>
                                    </div>
                                </label>
                                <label class="text-xs text-muted-foreground"
                                    >Frame (mm)<input v-model.number="sel.stroke_width" type="number" step="0.1" min="0" max="5" :class="inp"
                                /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Frame colour<input :value="sel.stroke ?? '#000000'" type="color" :class="[inp, 'p-0.5']" @input="sel.stroke = ($event.target as HTMLInputElement).value"
                                /></label>
                            </div>
                        </template>

                        <label class="mt-2 block text-xs text-muted-foreground"
                            >Print only when filled
                            <select v-model="sel.when" :class="inp">
                                <option :value="undefined">always</option>
                                <option v-for="(t, k) in placeholders" :key="k" :value="k">{{ t }}</option>
                            </select>
                        </label>

                        <div v-if="['text', 'barcode'].includes(sel.type)" class="mt-2">
                            <div class="mb-1 text-xs text-muted-foreground">Insert a placeholder:</div>
                            <div class="flex flex-wrap gap-1">
                                <button
                                    v-for="(t, k) in placeholders"
                                    :key="k"
                                    type="button"
                                    class="rounded border px-1.5 py-0.5 font-mono text-[11px] hover:bg-muted"
                                    :title="`${t}: ${data[k] || '–'}`"
                                    @click="insertPlaceholder(k as string)"
                                >
                                    {{ '{' + k + '}' }}
                                </button>
                            </div>
                        </div>
                    </section>

                    <!-- side -->
                    <section class="rounded-xl border p-3">
                        <h3 class="mb-2 text-sm font-semibold capitalize">{{ side }} side</h3>
                        <div class="flex flex-wrap items-center gap-2">
                            <Button size="sm" variant="outline" :disabled="bgBusy" @click="bgInput?.click()"
                                ><Upload /> {{ bgBusy ? 'Uploading…' : (side === 'front' ? design.front_bg : design.back_bg) ? 'Replace background' : 'Upload background' }}</Button
                            >
                            <Button v-if="side === 'front' ? design.front_bg : design.back_bg" size="sm" variant="ghost" class="text-destructive" @click="removeBg"
                                ><ImageOff /> Remove</Button
                            >
                            <label class="ml-auto flex items-center gap-1 text-xs text-muted-foreground"
                                >Colour <input v-model="form.settings[side].bg_color" type="color" class="h-7 w-10 rounded border p-0.5"
                            /></label>
                            <input ref="bgInput" type="file" accept="image/svg+xml,.svg,image/png,image/jpeg,image/webp" class="hidden" @change="uploadBg" />
                        </div>
                        <p v-if="bgError" class="mt-1 text-xs text-destructive">{{ bgError }}</p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            SVG, PNG or JPG for the whole card side ({{ form.width_mm }} × {{ form.height_mm }} mm, best {{ bgPx.w }} × {{ bgPx.h }} px). A picture with other
                            proportions is cut to fill the card. Change the size before uploading.
                        </p>
                        <ul class="mt-2 max-h-56 divide-y overflow-auto rounded-md border text-sm">
                            <li v-if="!els.length" class="px-2 py-2 text-xs text-muted-foreground">No elements on this side.</li>
                            <li
                                v-for="el in [...els].reverse()"
                                :key="el.id"
                                :class="['flex cursor-pointer items-center gap-2 px-2 py-1', selectedId === el.id ? 'bg-sky-50 dark:bg-sky-950' : 'hover:bg-muted']"
                                @click="selectedId = el.id"
                            >
                                <component :is="typeIcon[el.type]" class="size-3.5 shrink-0 text-muted-foreground" />
                                <span class="truncate text-xs" :class="{ 'opacity-50': !visible(el) }">{{ label(el) }}</span>
                            </li>
                        </ul>
                    </section>

                    <!-- card data -->
                    <section class="rounded-xl border p-3">
                        <h3 class="text-sm font-semibold">Card data</h3>
                        <p class="mb-2 text-xs text-muted-foreground">Only for this design – e.g. a shorter address than in the company settings.</p>
                        <div class="grid gap-2">
                            <label class="text-xs text-muted-foreground">Company name {company}<input v-model="form.settings.company" :class="inp" /></label>
                            <label class="text-xs text-muted-foreground"
                                >Address {address}<textarea v-model="form.settings.address" rows="3" :class="[inp, 'h-auto py-1']" placeholder="Street, city PIN&#10;State, India"
                            /></label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="text-xs text-muted-foreground">Website {website}<input v-model="form.settings.website" :class="inp" placeholder="www.example.in" /></label>
                                <label class="text-xs text-muted-foreground">Company phone {company_phone}<input v-model="form.settings.phone" :class="inp" /></label>
                                <label class="text-xs text-muted-foreground">Company e-mail {company_email}<input v-model="form.settings.email" :class="inp" /></label>
                                <label class="text-xs text-muted-foreground"
                                    >Valid for (years) {valid_till}<input v-model.number="form.settings.valid_years" type="number" min="0" max="10" :class="inp"
                                /></label>
                            </div>
                            <label class="text-xs text-muted-foreground"
                                >QR code
                                <select v-model="form.settings.qr.mode" :class="inp">
                                    <option value="vcard">Business card (vCard) – the phone saves the contact</option>
                                    <option value="text">Own text or link (placeholders allowed)</option>
                                </select>
                            </label>
                            <label v-if="form.settings.qr.mode === 'text'" class="text-xs text-muted-foreground"
                                >QR text
                                <textarea v-model="form.settings.qr.text" rows="2" :class="[inp, 'h-auto py-1 font-mono text-xs']" placeholder="https://www.example.in/team/{code}" />
                            </label>
                            <p v-else class="text-xs text-muted-foreground">
                                The vCard has the employee's name, position, company, mobile, e-mail, website and the address above – made automatically for each employee.
                            </p>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<style>
@font-face {
    font-family: 'CardPoppins';
    src: url('/fonts/cards/Poppins-Light.ttf') format('truetype');
    font-weight: 300;
}
@font-face {
    font-family: 'CardPoppins';
    src: url('/fonts/cards/Poppins-Regular.ttf') format('truetype');
    font-weight: 400;
}
@font-face {
    font-family: 'CardPoppins';
    src: url('/fonts/cards/Poppins-Medium.ttf') format('truetype');
    font-weight: 500;
}
@font-face {
    font-family: 'CardPoppins';
    src: url('/fonts/cards/Poppins-Bold.ttf') format('truetype');
    font-weight: 700;
}
</style>

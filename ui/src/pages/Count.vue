<script setup>
// The counting screen, keyboard and scanner first.
//
// Scan a bin label to work in that bin, then scan items: each scan adds one
// to the item's tally. Type "x12" (or "*12") to set the tally to 12, press
// Enter on an empty scan field (or in a quantity box) to save the selected
// line. Blind counts never receive an expected quantity from the server.
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { t } from '../i18n.js';
import { clientId } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Button, Badge },
    Inertia: { Head, Link },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Count stock' },
    count: { type: Object, required: true },
    lines: { type: Array, required: true },
    urls: { type: Object, required: true },
});

const rows = ref(props.lines.map((line) => ({ ...line })));
const summary = ref({ ...props.count });
const tally = reactive({});
const saving = reactive({});
const scan = ref('');
const scanInput = ref(null);
const bin = ref(null);
const selectedId = ref(null);
const feedback = ref({ kind: '', text: '' });

const norm = (value) => String(value ?? '').trim().toLowerCase();
const countable = (row) => row.can_count;

const visible = computed(() => (bin.value ? rows.value.filter((row) => row.location?.id === bin.value.id) : rows.value));
const remaining = computed(() => rows.value.filter(countable).length);

const say = (kind, text) => {
    feedback.value = { kind, text };
};

const select = (row) => {
    selectedId.value = row.id;
};

const focusScan = () => nextTick(() => scanInput.value?.focus());

const save = async (row) => {
    const quantity = Number(tally[row.id]);
    if (!row.can_count || saving[row.id]) return;
    if (tally[row.id] === undefined || tally[row.id] === '' || !Number.isInteger(quantity) || quantity < 0) {
        say('error', t('count.enterQuantity'));
        return;
    }

    saving[row.id] = clientId();
    try {
        const { data } = await window.axios.post(props.urls.entry.replace('__LINE__', row.id), {
            quantity,
            client_id: saving[row.id],
        });
        Object.assign(row, data.line);
        summary.value = data.count;
        delete tally[row.id];
        say('ok', t('count.saved', { sku: row.product.sku, qty: quantity }));
        const next = visible.value.find(countable) ?? rows.value.find(countable);
        selectedId.value = next?.id ?? null;
    } catch (error) {
        say('error', error.response?.data?.message ?? t('count.failed'));
    } finally {
        delete saving[row.id];
        focusScan();
    }
};

const onScan = () => {
    const code = scan.value.trim();
    scan.value = '';

    if (code === '') {
        const row = rows.value.find((r) => r.id === selectedId.value);
        if (row) save(row);
        return;
    }

    const qty = code.match(/^[x*](\d{1,7})$/i);
    if (qty) {
        const row = rows.value.find((r) => r.id === selectedId.value);
        if (!row) {
            say('error', t('count.selectFirst'));
            return;
        }
        tally[row.id] = Number(qty[1]);
        say('ok', t('count.quantitySet', { sku: row.product.sku, qty: qty[1] }));
        return;
    }

    const location = rows.value.find((r) => r.location && norm(r.location.code) === norm(code))?.location;
    if (location) {
        bin.value = location;
        selectedId.value = rows.value.find((r) => r.location?.id === location.id && countable(r))?.id ?? null;
        say('ok', t('count.inBin', { bin: location.code }));
        return;
    }

    const matches = rows.value.filter((r) => countable(r) && (norm(r.product.sku) === norm(code) || (r.product.barcode && norm(r.product.barcode) === norm(code))));
    const row = matches.find((r) => !bin.value || r.location?.id === bin.value.id) ?? null;

    if (!row) {
        say('error', matches.length ? t('count.notInBin', { code }) : t('count.unknown', { code }));
        return;
    }

    if (!bin.value && matches.length > 1) {
        say('error', t('count.scanBinFirst', { code }));
        return;
    }

    select(row);
    tally[row.id] = (Number(tally[row.id]) || 0) + 1;
    say('ok', t('count.plusOne', { sku: row.product.sku, qty: tally[row.id] }));
};

const stateVariant = (state) => ({ to_count: 'info', recount: 'warning', waiting: 'neutral', done: 'success' })[state] ?? 'neutral';

onMounted(() => {
    selectedId.value = rows.value.find(countable)?.id ?? null;
    focusScan();
});
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="`${count.number} ${count.name ?? ''}`" :description="count.blind ? t('count.blindNote') : t('count.openNote')">
                <template #actions>
                    <Button as="a" :href="urls.sheet" variant="secondary" target="_blank" rel="noopener">{{ t('queue.sheet') }}</Button>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <div class="cycle-counts-scanbar">
                <label for="cc-scan" class="cycle-counts-label">{{ t('count.scan') }}</label>
                <input
                    id="cc-scan"
                    ref="scanInput"
                    v-model="scan"
                    class="cycle-counts-input cycle-counts-input--scan"
                    type="text"
                    inputmode="text"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    @keydown.enter.prevent="onScan"
                    @keydown.esc.prevent="bin = null; say('ok', t('count.allBins'))"
                />
                <p class="cycle-counts-help">{{ t('count.scanHelp') }}</p>
                <div class="cycle-counts-meta" aria-live="polite">
                    <span v-if="bin">{{ t('common.bin') }}: <strong class="cycle-counts-code">{{ bin.code }}</strong></span>
                    <span>{{ t('count.remaining', { n: remaining }) }}</span>
                    <span v-if="feedback.text" :class="['cycle-counts-feedback', `cycle-counts-feedback--${feedback.kind}`]">{{ feedback.text }}</span>
                </div>
            </div>

            <div class="cycle-counts-table-wrap">
                <table class="cycle-counts-table">
                    <thead>
                        <tr>
                            <th>{{ t('common.product') }}</th>
                            <th v-if="!count.blind" class="cycle-counts-num">{{ t('common.expected') }}</th>
                            <th class="cycle-counts-num">{{ t('count.quantity') }}</th>
                            <th class="cycle-counts-hide-sm">{{ t('common.status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in visible" :key="row.id" :class="{ 'cycle-counts-row-active': row.id === selectedId }" @click="select(row)">
                            <td>
                                <div class="cycle-counts-faint">
                                    <span class="cycle-counts-code">{{ row.location?.code ?? t('common.unbinned') }}</span>
                                    <span class="cycle-counts-code"> / {{ row.product.sku }}</span>
                                </div>
                                <div>{{ row.product.name }}</div>
                            </td>
                            <td v-if="!count.blind" class="cycle-counts-num">{{ row.expected }}</td>
                            <td class="cycle-counts-num">
                                <div v-if="row.can_count" class="cycle-counts-inline-form" style="justify-content: flex-end">
                                    <label :for="`cc-qty-${row.id}`" class="cycle-counts-visually-hidden">{{ t('count.quantityFor', { sku: row.product.sku }) }}</label>
                                    <input
                                        :id="`cc-qty-${row.id}`"
                                        v-model="tally[row.id]"
                                        class="cycle-counts-input cycle-counts-input--qty"
                                        type="number"
                                        min="0"
                                        inputmode="numeric"
                                        @focus="select(row)"
                                        @keydown.enter.prevent="save(row)"
                                    />
                                    <Button size="sm" :disabled="Boolean(saving[row.id])" @click.stop="save(row)">{{ t('count.save') }}</Button>
                                </div>
                                <span v-else-if="row.my_count !== null && row.my_count !== undefined">{{ row.my_count }}</span>
                                <span v-else class="cycle-counts-faint">{{ t(`count.states.${row.state}`) }}</span>
                            </td>
                            <td class="cycle-counts-hide-sm"><Badge :variant="stateVariant(row.state)" size="sm">{{ t(`count.states.${row.state}`) }}</Badge></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-if="remaining === 0" class="cycle-counts-notice cycle-counts-notice--success">
                {{ t('count.allDone') }} <Link :href="urls.back">{{ t('common.back') }}</Link>
            </p>
        </div>
    </AppLayout>
</template>

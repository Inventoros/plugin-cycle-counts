<script setup>
// A printable count sheet, grouped in walking order (by bin). Blind counts
// print without expected quantities, the same as the counting screen.
import { t } from '../i18n.js';
import { date } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { Button },
    Inertia: { Head },
} = window.Inventoros;

defineProps({
    title: { type: String, default: 'Count sheet' },
    count: { type: Object, required: true },
    lines: { type: Array, required: true },
    printedBy: { type: String, default: '' },
    urls: { type: Object, required: true },
});

const today = new Date().toISOString().slice(0, 10);
const print = () => window.print();
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <div class="cycle-counts-toolbar cycle-counts-noprint">
                <Button @click="print">{{ t('sheet.print') }}</Button>
                <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
            </div>

            <section class="cycle-counts-sheet">
                <h1>{{ t('sheet.heading', { number: count.number }) }} {{ count.name }}</h1>
                <div class="cycle-counts-sheet-meta">
                    <span>{{ t('common.where') }}: {{ count.location ? `${count.location.code} - ${count.location.name}` : t('common.allBins') }}</span>
                    <span v-if="count.due_on">{{ t('common.dueOn') }}: {{ date(count.due_on) }}</span>
                    <span>{{ t('sheet.printed', { name: printedBy, date: date(today) }) }}</span>
                    <span>{{ count.blind ? t('sheet.blind') : t('common.notBlind') }}</span>
                </div>

                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>{{ t('common.bin') }}</th>
                            <th>{{ t('common.sku') }}</th>
                            <th>{{ t('common.product') }}</th>
                            <th>{{ t('sheet.barcode') }}</th>
                            <th v-if="!count.blind">{{ t('common.expected') }}</th>
                            <th>{{ t('common.counted') }}</th>
                            <th>{{ t('sheet.initials') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(line, index) in lines" :key="line.id">
                            <td>{{ index + 1 }}</td>
                            <td>{{ line.location?.code ?? t('common.unbinned') }}</td>
                            <td>{{ line.product.sku }}</td>
                            <td>{{ line.product.name }}</td>
                            <td>{{ line.product.barcode ?? '' }}</td>
                            <td v-if="!count.blind">{{ line.expected }}</td>
                            <td class="cycle-counts-box"></td>
                            <td class="cycle-counts-box"></td>
                        </tr>
                    </tbody>
                </table>

                <div class="cycle-counts-sheet-sign">
                    <span>{{ t('sheet.countedBy') }}</span>
                    <span>{{ t('sheet.date') }}</span>
                    <span>{{ t('sheet.enteredBy') }}</span>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

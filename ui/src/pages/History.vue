<script setup>
// Count history per SKU and per location: every approved line, newest
// first, with how often the count matched the records.
import { computed } from 'vue';
import { t } from '../i18n.js';
import { dateTime, number, percent, signed, varianceClass } from '../lib/format.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button, StatTile },
    Inertia: { Head, Link, router },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'Count history' },
    lines: { type: Array, default: () => [] },
    stats: { type: Object, required: true },
    by_product: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    locations: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const go = (params) => router.get(props.urls.self, Object.fromEntries(Object.entries(params).filter(([, v]) => v)), { preserveScroll: true });
const filterLocation = (event) => go({ product: props.filters.product, location: event.target.value });
const productHref = (id) => `${props.urls.self}?product=${id}`;

const productLabel = computed(() => {
    if (!props.filters.product) return null;
    const match = props.lines[0]?.product ?? props.by_product.find((row) => row.product.id === props.filters.product)?.product;
    return match ? `${match.sku} ${match.name}` : `#${props.filters.product}`;
});
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="t('history.title')" :description="t('history.description')">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <div class="cycle-counts-toolbar">
                <label for="cc-loc" class="cycle-counts-label">{{ t('common.bin') }}</label>
                <select id="cc-loc" class="cycle-counts-select" :value="filters.location ?? ''" @change="filterLocation">
                    <option value="">{{ t('common.allBins') }}</option>
                    <option v-for="location in locations" :key="location.id" :value="location.id">{{ location.code }} - {{ location.name }}</option>
                </select>
                <span v-if="productLabel" class="cycle-counts-chip">
                    {{ productLabel }}
                    <button type="button" :aria-label="t('history.clearProduct')" @click="go({ location: filters.location })">&times;</button>
                </span>
            </div>

            <div class="cycle-counts-tiles">
                <StatTile :label="t('history.stats.counts')" :value="number(stats.counts)" />
                <StatTile :label="t('history.stats.lines')" :value="number(stats.lines)" />
                <StatTile :label="t('history.stats.accuracy')" :value="stats.accuracy_percent === null ? '-' : percent(stats.accuracy_percent)" :hint="t('history.stats.accuracyHint')" />
                <StatTile :label="t('history.stats.net')" :value="signed(stats.net_variance)" />
                <StatTile :label="t('history.stats.mean')" :value="stats.mean_absolute_variance === null ? '-' : number(stats.mean_absolute_variance)" />
            </div>

            <section v-if="by_product.length">
                <h2 class="cycle-counts-section-title">{{ t('history.bySku') }}</h2>
                <div class="cycle-counts-table-wrap">
                    <table class="cycle-counts-table">
                        <thead>
                            <tr>
                                <th>{{ t('common.product') }}</th>
                                <th class="cycle-counts-num">{{ t('history.stats.lines') }}</th>
                                <th class="cycle-counts-num">{{ t('history.stats.accuracy') }}</th>
                                <th class="cycle-counts-num">{{ t('history.stats.net') }}</th>
                                <th class="cycle-counts-num">{{ t('history.absolute') }}</th>
                                <th>{{ t('history.last') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in by_product" :key="row.product.id">
                                <td><Link :href="productHref(row.product.id)" class="cycle-counts-code">{{ row.product.sku }}</Link> {{ row.product.name }}</td>
                                <td class="cycle-counts-num">{{ row.lines }}</td>
                                <td class="cycle-counts-num">{{ percent(row.accuracy_percent) }}</td>
                                <td :class="['cycle-counts-num', varianceClass(row.net_variance)]">{{ signed(row.net_variance) }}</td>
                                <td class="cycle-counts-num">{{ number(row.absolute_variance) }}</td>
                                <td class="cycle-counts-nowrap">{{ dateTime(row.last_counted) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section>
                <h2 class="cycle-counts-section-title">{{ t('history.lines') }}</h2>
                <div v-if="lines.length" class="cycle-counts-table-wrap">
                    <table class="cycle-counts-table">
                        <thead>
                            <tr>
                                <th>{{ t('history.when') }}</th>
                                <th>{{ t('common.count') }}</th>
                                <th>{{ t('common.bin') }}</th>
                                <th>{{ t('common.product') }}</th>
                                <th class="cycle-counts-num">{{ t('common.expected') }}</th>
                                <th class="cycle-counts-num">{{ t('common.counted') }}</th>
                                <th class="cycle-counts-num">{{ t('common.difference') }}</th>
                                <th>{{ t('review.reason') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="line in lines" :key="line.id">
                                <td class="cycle-counts-nowrap">{{ dateTime(line.posted_at) }}</td>
                                <td>{{ line.number }}</td>
                                <td class="cycle-counts-code">{{ line.location?.code ?? t('common.unbinned') }}</td>
                                <td><Link :href="productHref(line.product.id)" class="cycle-counts-code">{{ line.product.sku }}</Link> {{ line.product.name }}</td>
                                <td class="cycle-counts-num">{{ number(line.expected) }}</td>
                                <td class="cycle-counts-num">{{ number(line.counted) }}</td>
                                <td :class="['cycle-counts-num', varianceClass(line.variance)]">{{ signed(line.variance) }}</td>
                                <td class="cycle-counts-muted">{{ line.reason ?? '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <Card v-else>
                    <p class="cycle-counts-empty">{{ t('history.empty') }}</p>
                </Card>
            </section>
        </div>
    </AppLayout>
</template>

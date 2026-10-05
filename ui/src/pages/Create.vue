<script setup>
// New count: what to count (a bin, a list of SKUs, or a draft stock audit),
// who counts it and by when, and how strict the recount rule is.
import { ref, watch } from 'vue';
import { t } from '../i18n.js';

const {
    layouts: { AppLayout },
    ui: { PageHeader, Card, Button },
    Inertia: { Head, useForm },
} = window.Inventoros;

const props = defineProps({
    title: { type: String, default: 'New cycle count' },
    locations: { type: Array, default: () => [] },
    drafts: { type: Array, default: () => [] },
    counters: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    defaults: { type: Object, required: true },
    restricted: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const form = useForm({
    kind: 'location',
    name: '',
    location_id: '',
    product_ids: [],
    stock_audit_id: '',
    assignee_user_id: '',
    assignee_team_id: '',
    due_on: '',
    blind: Boolean(props.defaults.blind_by_default),
    tolerance_percent: props.defaults.tolerance_percent ?? 5,
    tolerance_value: props.defaults.tolerance_value ?? '',
    require_second_counter: Boolean(props.defaults.require_second_counter),
    max_recounts: props.defaults.max_recounts ?? 1,
});

// Assign to a person OR a team.
const assignTo = ref('');
watch(assignTo, (value) => {
    form.assignee_user_id = value.startsWith('u:') ? Number(value.slice(2)) : '';
    form.assignee_team_id = value.startsWith('t:') ? Number(value.slice(2)) : '';
});

// SKU picker.
const search = ref('');
const suggestions = ref([]);
const picked = ref([]);
let timer = null;
watch(search, (term) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        if (term.trim() === '') {
            suggestions.value = [];
            return;
        }
        const { data } = await window.axios.get(props.urls.products, { params: { search: term } });
        suggestions.value = data.products.filter((p) => !picked.value.some((x) => x.id === p.id));
    }, 200);
});
const pick = (product) => {
    picked.value.push(product);
    form.product_ids = picked.value.map((p) => p.id);
    suggestions.value = suggestions.value.filter((p) => p.id !== product.id);
};
const unpick = (product) => {
    picked.value = picked.value.filter((p) => p.id !== product.id);
    form.product_ids = picked.value.map((p) => p.id);
};
const pickFirst = () => {
    if (suggestions.value.length) {
        pick(suggestions.value[0]);
        search.value = '';
    }
};

const submit = () =>
    form
        .transform((data) => {
            const payload = { ...data };
            for (const key of ['location_id', 'stock_audit_id', 'assignee_user_id', 'assignee_team_id', 'due_on']) {
                if (payload[key] === '') payload[key] = null;
            }
            if (payload.tolerance_value === '') payload.tolerance_value = null;
            if (payload.kind !== 'location') payload.location_id = null;
            if (payload.kind !== 'sku') payload.product_ids = null;
            if (payload.kind !== 'audit') payload.stock_audit_id = null;
            return payload;
        })
        .post(props.urls.store);
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="cycle-counts-page">
            <PageHeader :title="t('create.title')" :description="t('create.description')">
                <template #actions>
                    <Button as="Link" :href="urls.back" variant="secondary">{{ t('common.back') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <form class="cycle-counts-form" @submit.prevent="submit">
                    <fieldset class="cycle-counts-field">
                        <legend class="cycle-counts-label">{{ t('create.what') }}</legend>
                        <div class="cycle-counts-segmented">
                            <label><input v-model="form.kind" type="radio" value="location" />{{ t('create.kinds.location') }}</label>
                            <label><input v-model="form.kind" type="radio" value="sku" />{{ t('create.kinds.sku') }}</label>
                            <label><input v-model="form.kind" type="radio" value="audit" />{{ t('create.kinds.audit') }}</label>
                        </div>
                        <p class="cycle-counts-help">{{ t(`create.kindHelp.${form.kind}`) }}</p>
                        <p v-if="form.kind === 'sku' && restricted" class="cycle-counts-notice cycle-counts-notice--warning">{{ t('create.skuRestricted') }}</p>
                    </fieldset>

                    <div v-if="form.kind === 'location'" class="cycle-counts-field">
                        <label for="cc-location" class="cycle-counts-label">{{ t('create.location') }}</label>
                        <select id="cc-location" v-model="form.location_id" class="cycle-counts-select" required>
                            <option value="" disabled>{{ t('create.chooseLocation') }}</option>
                            <option v-for="location in locations" :key="location.id" :value="location.id">
                                {{ location.code }} - {{ location.name }}{{ location.warehouse ? ` (${location.warehouse})` : '' }}
                            </option>
                        </select>
                    </div>

                    <div v-if="form.kind === 'sku'" class="cycle-counts-field">
                        <label for="cc-search" class="cycle-counts-label">{{ t('create.products') }}</label>
                        <input
                            id="cc-search"
                            v-model="search"
                            class="cycle-counts-input"
                            type="search"
                            autocomplete="off"
                            :placeholder="t('create.searchProducts')"
                            @keydown.enter.prevent="pickFirst"
                        />
                        <div v-if="suggestions.length" class="cycle-counts-suggestions" role="listbox">
                            <button v-for="product in suggestions" :key="product.id" type="button" role="option" @click="pick(product)">
                                <span class="cycle-counts-code">{{ product.sku }}</span> {{ product.name }}
                            </button>
                        </div>
                        <div class="cycle-counts-chips">
                            <span v-for="product in picked" :key="product.id" class="cycle-counts-chip">
                                <span class="cycle-counts-code">{{ product.sku }}</span>
                                <button type="button" :aria-label="t('create.remove', { sku: product.sku })" @click="unpick(product)">&times;</button>
                            </span>
                        </div>
                    </div>

                    <div v-if="form.kind === 'audit'" class="cycle-counts-field">
                        <label for="cc-audit" class="cycle-counts-label">{{ t('create.draft') }}</label>
                        <select id="cc-audit" v-model="form.stock_audit_id" class="cycle-counts-select" required>
                            <option value="" disabled>{{ drafts.length ? t('create.chooseDraft') : t('create.noDrafts') }}</option>
                            <option v-for="audit in drafts" :key="audit.id" :value="audit.id">
                                {{ audit.number }} - {{ audit.name }} ({{ t('create.items', { n: audit.items }) }}{{ audit.scheduled ? `, ${t('create.scheduled')}` : '' }})
                            </option>
                        </select>
                    </div>

                    <div class="cycle-counts-field">
                        <label for="cc-name" class="cycle-counts-label">{{ t('create.name') }}</label>
                        <input id="cc-name" v-model="form.name" class="cycle-counts-input" type="text" maxlength="255" :placeholder="t('create.namePlaceholder')" />
                    </div>

                    <div class="cycle-counts-form-row">
                        <div class="cycle-counts-field">
                            <label for="cc-assign" class="cycle-counts-label">{{ t('common.assignedTo') }}</label>
                            <select id="cc-assign" v-model="assignTo" class="cycle-counts-select">
                                <option value="">{{ t('common.anyone') }}</option>
                                <optgroup v-if="counters.length" :label="t('create.people')">
                                    <option v-for="person in counters" :key="`u${person.id}`" :value="`u:${person.id}`">{{ person.name }}</option>
                                </optgroup>
                                <optgroup v-if="teams.length" :label="t('create.teams')">
                                    <option v-for="team in teams" :key="`t${team.id}`" :value="`t:${team.id}`">{{ team.name }}</option>
                                </optgroup>
                            </select>
                        </div>
                        <div class="cycle-counts-field">
                            <label for="cc-due" class="cycle-counts-label">{{ t('common.dueOn') }}</label>
                            <input id="cc-due" v-model="form.due_on" class="cycle-counts-input" type="date" />
                        </div>
                    </div>

                    <label class="cycle-counts-check">
                        <input v-model="form.blind" type="checkbox" />
                        <span>
                            <strong>{{ t('create.blind') }}</strong><br />
                            <span class="cycle-counts-help">{{ t('create.blindHelp') }}</span>
                        </span>
                    </label>

                    <div class="cycle-counts-form-row">
                        <div class="cycle-counts-field">
                            <label for="cc-tol" class="cycle-counts-label">{{ t('settings.tolerancePercent') }}</label>
                            <input id="cc-tol" v-model="form.tolerance_percent" class="cycle-counts-input" type="number" min="0" max="1000" step="0.01" />
                        </div>
                        <div class="cycle-counts-field">
                            <label for="cc-tolv" class="cycle-counts-label">{{ t('settings.toleranceValue') }}</label>
                            <input id="cc-tolv" v-model="form.tolerance_value" class="cycle-counts-input" type="number" min="0" step="0.01" :placeholder="t('settings.off')" />
                        </div>
                        <div class="cycle-counts-field">
                            <label for="cc-max" class="cycle-counts-label">{{ t('settings.maxRecounts') }}</label>
                            <input id="cc-max" v-model="form.max_recounts" class="cycle-counts-input" type="number" min="0" max="5" />
                        </div>
                    </div>
                    <p class="cycle-counts-help">{{ t('settings.toleranceHelp') }}</p>

                    <label class="cycle-counts-check">
                        <input v-model="form.require_second_counter" type="checkbox" />
                        <span>{{ t('settings.secondCounter') }}</span>
                    </label>

                    <p v-for="(message, field) in form.errors" :key="field" class="cycle-counts-error">{{ message }}</p>

                    <div>
                        <Button type="submit" :disabled="form.processing">{{ t('create.submit') }}</Button>
                    </div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>

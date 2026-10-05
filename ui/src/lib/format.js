// Small display helpers shared by the pages.

const locale = () => document.documentElement.lang || undefined;

export const date = (iso) => (iso ? new Date(`${iso}${iso.length === 10 ? 'T00:00:00' : ''}`).toLocaleDateString(locale()) : '');

export const dateTime = (iso) => (iso ? new Date(iso).toLocaleString(locale()) : '');

export const number = (value) => (value === null || value === undefined ? '' : Number(value).toLocaleString(locale()));

export const signed = (value) => {
    if (value === null || value === undefined) return '';
    const n = Number(value);
    return `${n > 0 ? '+' : ''}${n.toLocaleString(locale())}`;
};

export const percent = (value) => (value === null || value === undefined ? '' : `${Number(value).toLocaleString(locale(), { maximumFractionDigits: 2 })}%`);

export const money = (value) =>
    value === null || value === undefined ? '' : Number(value).toLocaleString(locale(), { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// Status -> Badge variant (Badge: neutral, brand, success, warning, danger, info).
export const statusVariant = (status) =>
    ({
        counting: 'info',
        review: 'warning',
        pending_approval: 'brand',
        completed: 'success',
        cancelled: 'neutral',
        closed_in_core: 'neutral',
        pending: 'neutral',
        recount: 'warning',
        counted: 'info',
        posted: 'success',
    })[status] ?? 'neutral';

export const varianceClass = (value) => {
    if (value === null || value === undefined || Number(value) === 0) return 'cycle-counts-zero';
    return Number(value) > 0 ? 'cycle-counts-over' : 'cycle-counts-under';
};

// A request id per submission, so a retried or double-tapped request is
// recorded once.
export const clientId = () =>
    (window.crypto && typeof window.crypto.randomUUID === 'function')
        ? window.crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;

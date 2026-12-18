import { i18n } from '@/i18n';

/**
 * Locale-aware formatters for sizes and dates, built on `Intl` and the
 * active app locale (see `@/i18n`), never on the browser default. Reading
 * `i18n.global.locale.value` inside each call makes templates that use
 * these functions re-render when the language is switched.
 */

export type DateInput = string | number | Date | null | undefined;

export type UseFormatReturn = {
    formatBytes: (bytes: number | null | undefined) => string;
    formatNumber: (value: number | null | undefined) => string;
    formatDate: (
        value: DateInput,
        options?: Intl.DateTimeFormatOptions,
    ) => string;
    formatDateTime: (
        value: DateInput,
        options?: Intl.DateTimeFormatOptions,
    ) => string;
    formatRelative: (value: DateInput, now?: DateInput) => string;
};

const LOCALE_TAGS: Record<string, string> = {
    en: 'en-US',
    it: 'it-IT',
};

const BYTE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'] as const;

const numberFormats = new Map<string, Intl.NumberFormat>();
const dateFormats = new Map<string, Intl.DateTimeFormat>();
const relativeFormats = new Map<string, Intl.RelativeTimeFormat>();

function activeLocaleTag(): string {
    return LOCALE_TAGS[i18n.global.locale.value] ?? 'en-US';
}

function numberFormat(tag: string, fractionDigits: number): Intl.NumberFormat {
    const cacheKey = `${tag}|${fractionDigits}`;
    let format = numberFormats.get(cacheKey);

    if (!format) {
        format = new Intl.NumberFormat(tag, {
            maximumFractionDigits: fractionDigits,
        });
        numberFormats.set(cacheKey, format);
    }

    return format;
}

function dateFormat(
    tag: string,
    options: Intl.DateTimeFormatOptions,
): Intl.DateTimeFormat {
    const cacheKey = `${tag}|${JSON.stringify(options)}`;
    let format = dateFormats.get(cacheKey);

    if (!format) {
        format = new Intl.DateTimeFormat(tag, options);
        dateFormats.set(cacheKey, format);
    }

    return format;
}

function relativeFormat(tag: string): Intl.RelativeTimeFormat {
    let format = relativeFormats.get(tag);

    if (!format) {
        format = new Intl.RelativeTimeFormat(tag, { numeric: 'auto' });
        relativeFormats.set(tag, format);
    }

    return format;
}

function toDate(value: DateInput): Date | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const date = value instanceof Date ? value : new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
}

/**
 * Human-readable size with binary steps (1 KB = 1024 B, as everywhere else
 * in the app) and the decimal separator of the active locale:
 * "1.5 MB" in English, "1,5 MB" in Italian. Returns '' for a missing or
 * invalid value.
 */
export function formatBytes(bytes: number | null | undefined): string {
    if (bytes === null || bytes === undefined || !Number.isFinite(bytes)) {
        return '';
    }

    let value = Math.max(0, bytes);
    let unit = 0;

    while (unit < BYTE_UNITS.length - 1) {
        // Bytes have no decimals, KB and MB one, GB and above two.
        const digits = unit === 0 ? 0 : unit < 3 ? 1 : 2;
        const rounded = Number(value.toFixed(digits));

        // Compare the rounded value so 1023.99 KB becomes "1 MB" and
        // never "1,024 KB".
        if (rounded < 1024) {
            break;
        }

        value /= 1024;
        unit++;
    }

    const digits = unit === 0 ? 0 : unit < 3 ? 1 : 2;

    return `${numberFormat(activeLocaleTag(), digits).format(value)} ${BYTE_UNITS[unit]}`;
}

/**
 * Whole or decimal number with the locale's grouping ("12,345" /
 * "12.345"). Returns '' for a missing or non-finite value.
 */
export function formatNumber(value: number | null | undefined): string {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return '';
    }

    return numberFormat(activeLocaleTag(), 2).format(value);
}

/**
 * Calendar date, by default in the medium style ("Dec 5, 2026" /
 * "5 dic 2026"). Returns '' for a missing or invalid value.
 */
export function formatDate(
    value: DateInput,
    options: Intl.DateTimeFormatOptions = { dateStyle: 'medium' },
): string {
    const date = toDate(value);

    return date ? dateFormat(activeLocaleTag(), options).format(date) : '';
}

/**
 * Date and time, by default "Dec 5, 2026, 5:30 PM" / "5 dic 2026, 17:30".
 * Returns '' for a missing or invalid value.
 */
export function formatDateTime(
    value: DateInput,
    options: Intl.DateTimeFormatOptions = {
        dateStyle: 'medium',
        timeStyle: 'short',
    },
): string {
    return formatDate(value, options);
}

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

const RELATIVE_STEPS: {
    below: number;
    size: number;
    unit: Intl.RelativeTimeFormatUnit;
}[] = [
    { below: HOUR, size: MINUTE, unit: 'minute' },
    { below: DAY, size: HOUR, unit: 'hour' },
    { below: 7 * DAY, size: DAY, unit: 'day' },
    { below: 30 * DAY, size: 7 * DAY, unit: 'week' },
    { below: 365 * DAY, size: 30 * DAY, unit: 'month' },
    { below: Infinity, size: 365 * DAY, unit: 'year' },
];

/**
 * Distance from `now` in words: "now", "5 minutes ago", "yesterday",
 * "in 3 days" / "ora", "5 minuti fa", "ieri", "tra 3 giorni". Returns ''
 * for a missing or invalid value.
 */
export function formatRelative(
    value: DateInput,
    now: DateInput = Date.now(),
): string {
    const date = toDate(value);
    const reference = toDate(now);

    if (!date || !reference) {
        return '';
    }

    const format = relativeFormat(activeLocaleTag());
    const diff = date.getTime() - reference.getTime();
    const distance = Math.abs(diff);

    if (distance < 45 * SECOND) {
        return format.format(0, 'second');
    }

    for (const step of RELATIVE_STEPS) {
        if (distance < step.below) {
            const amount = Math.max(1, Math.floor(distance / step.size));

            return format.format(diff < 0 ? -amount : amount, step.unit);
        }
    }

    return '';
}

export function useFormat(): UseFormatReturn {
    return {
        formatBytes,
        formatNumber,
        formatDate,
        formatDateTime,
        formatRelative,
    };
}

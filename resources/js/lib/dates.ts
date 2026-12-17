/**
 * Datas das listas no padrão brasileiro. As datas chegam como "2026-10-30"
 * ou "2026-10-30T00:00:00..." e são lidas como dia local (sem fuso).
 */

const weekdays = ['dom', 'seg', 'ter', 'qua', 'qui', 'sex', 'sáb'];

function parts(value: string | null | undefined) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value ?? '');

    return match
        ? {
              year: Number(match[1]),
              month: Number(match[2]),
              day: Number(match[3]),
          }
        : null;
}

/** "2026-10-30" → "30/10/2026"; vazio → "—". */
export function dateLabel(value: string | null | undefined): string {
    const date = parts(value);

    if (!date) {
        return '—';
    }

    return `${String(date.day).padStart(2, '0')}/${String(date.month).padStart(2, '0')}/${date.year}`;
}

/** Dias entre hoje e a data (negativo = passou). */
export function daysFromToday(value: string | null | undefined): number | null {
    const date = parts(value);

    if (!date) {
        return null;
    }

    const now = new Date();
    const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());

    return Math.round(
        (Date.UTC(date.year, date.month - 1, date.day) - today) / 86_400_000,
    );
}

/** "Hoje", "Amanhã", "Ontem" ou o dia da semana abreviado. */
export function dayHint(value: string | null | undefined): string | null {
    const date = parts(value);
    const days = daysFromToday(value);

    if (!date || days === null) {
        return null;
    }

    if (days === 0) {
        return 'Hoje';
    }

    if (days === 1) {
        return 'Amanhã';
    }

    if (days === -1) {
        return 'Ontem';
    }

    return weekdays[
        new Date(Date.UTC(date.year, date.month - 1, date.day)).getUTCDay()
    ];
}

/** Data na semana atual, de segunda a domingo. */
export function isThisWeek(value: string | null | undefined): boolean {
    const days = daysFromToday(value);

    if (days === null) {
        return false;
    }

    // Dias desde a segunda-feira desta semana (domingo = 6).
    const sinceMonday = (new Date().getDay() + 6) % 7;

    return days >= -sinceMonday && days <= 6 - sinceMonday;
}

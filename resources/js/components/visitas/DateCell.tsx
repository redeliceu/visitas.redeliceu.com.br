import { dateLabel, dayHint, daysFromToday } from '@/lib/dates';

/**
 * Data no padrão dd/mm/aaaa com uma dica embaixo (Hoje, Amanhã, dia da
 * semana). Com `overdue`, um compromisso que já passou sem registro aparece
 * como vencido (ex.: agendamento ainda "Agendado" de dias atrás).
 */
export default function DateCell({
    value,
    overdue = false,
}: {
    value: string | null | undefined;
    overdue?: boolean;
}) {
    const days = daysFromToday(value);
    const late = overdue && days !== null && days < 0;
    const hint = late
        ? `vencido há ${-days} ${days === -1 ? 'dia' : 'dias'}`
        : dayHint(value);

    return (
        <span
            className={`date-cell${late ? ' late' : ''}${days === 0 ? ' today' : ''}`}
        >
            <span>{dateLabel(value)}</span>
            {hint && <small>{hint}</small>}
        </span>
    );
}

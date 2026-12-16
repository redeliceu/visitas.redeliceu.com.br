import { router, usePage } from '@inertiajs/react';
import type { KeyboardEvent } from 'react';
import { useEffect, useRef, useState } from 'react';

export type Filters = { inicio: string | null; fim: string | null };

const isoDate = (date: Date) =>
    [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');

const brDate = (value: string) => value.split('-').reverse().join('/');

const shortRange = ({ inicio, fim }: Filters) =>
    inicio === fim
        ? brDate(inicio ?? '').slice(0, 5)
        : `${brDate(inicio ?? '').slice(0, 5)} a ${brDate(fim ?? '').slice(0, 5)}`;

/** Texto do botão: o período em vigor, com o ano. */
function rangeText({ inicio, fim }: Filters): string {
    if (inicio && fim) {
        return inicio === fim
            ? brDate(inicio)
            : `${brDate(inicio).slice(0, inicio.slice(0, 4) === fim.slice(0, 4) ? 5 : 10)} a ${brDate(fim)}`;
    }

    return periodLabel({ inicio, fim });
}

/** Atalhos de período; "Tudo" limpa o filtro. */
function presets(): Array<{ label: string; filters: Filters }> {
    const now = new Date();
    const day = (offset: number) =>
        new Date(now.getFullYear(), now.getMonth(), now.getDate() + offset);
    const today = isoDate(now);
    // Semana começando na segunda.
    const monday = isoDate(day(-((now.getDay() + 6) % 7)));

    return [
        { label: 'Tudo', filters: { inicio: null, fim: null } },
        { label: 'Hoje', filters: { inicio: today, fim: today } },
        { label: 'Esta semana', filters: { inicio: monday, fim: today } },
        {
            label: 'Este mês',
            filters: {
                inicio: isoDate(new Date(now.getFullYear(), now.getMonth(), 1)),
                fim: today,
            },
        },
        {
            label: 'Mês passado',
            filters: {
                inicio: isoDate(
                    new Date(now.getFullYear(), now.getMonth() - 1, 1),
                ),
                fim: isoDate(new Date(now.getFullYear(), now.getMonth(), 0)),
            },
        },
    ];
}

export function periodLabel({ inicio, fim }: Filters): string {
    if (inicio && fim) {
        return inicio === fim
            ? `Dia ${brDate(inicio)}`
            : `De ${brDate(inicio)} a ${brDate(fim)}`;
    }
    if (inicio) {
        return `A partir de ${brDate(inicio)}`;
    }
    if (fim) {
        return `Até ${brDate(fim)}`;
    }

    return 'Acumulado histórico';
}

/** Botão com o período em vigor; o menu traz os atalhos e um intervalo livre. */
export function PeriodMenu({
    filters,
    onApply,
    emptyLabel = 'Acumulado histórico',
    requireDates = false,
    max,
}: {
    filters: Filters;
    onApply: (filters: Filters) => void;
    /** Texto do botão sem período escolhido. */
    emptyLabel?: string;
    /** A tela sempre precisa das duas datas: sem "Tudo". */
    requireDates?: boolean;
    max?: string;
}) {
    const [open, setOpen] = useState(false);
    const [start, setStart] = useState('');
    const [end, setEnd] = useState('');
    const root = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);

    const options = presets().filter(
        (preset) => !requireDates || preset.filters.inicio,
    );
    const matches = (other: Filters) =>
        other.inicio === filters.inicio && other.fim === filters.fim;
    const current = options.find((preset) => matches(preset.filters));
    const empty = !filters.inicio && !filters.fim;
    const reversed = Boolean(start && end && start > end);
    const incomplete = requireDates ? !start || !end : !start && !end;

    useEffect(() => {
        if (!open) {
            return;
        }

        function outside(event: PointerEvent) {
            if (!root.current?.contains(event.target as Node)) {
                setOpen(false);
            }
        }

        document.addEventListener('pointerdown', outside);

        return () => document.removeEventListener('pointerdown', outside);
    }, [open]);

    function toggle() {
        // Os campos partem sempre do período em vigor.
        setStart(filters.inicio ?? '');
        setEnd(filters.fim ?? '');
        setOpen((value) => !value);
    }

    function close() {
        setOpen(false);
        trigger.current?.focus();
    }

    function apply(next: Filters) {
        close();
        onApply(next);
    }

    function applyRange() {
        if (!reversed && !incomplete) {
            apply({ inicio: start || null, fim: end || null });
        }
    }

    function keys(event: KeyboardEvent<HTMLDivElement>) {
        if (event.key === 'Escape' && open) {
            event.stopPropagation();
            close();
        }

        // Enter nas datas aplica o intervalo, sem enviar o formulário da tela.
        if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
            event.preventDefault();
            applyRange();
        }
    }

    return (
        <div className="pm" onKeyDown={keys} ref={root}>
            <button
                aria-expanded={open}
                aria-haspopup="dialog"
                className="pm-trigger"
                onClick={toggle}
                ref={trigger}
                type="button"
            >
                <i aria-hidden="true" className="far fa-calendar" />
                {empty ? (
                    <span>{emptyLabel}</span>
                ) : (
                    <>
                        <small>{current?.label ?? 'Período'}</small>
                        <span>{rangeText(filters)}</span>
                    </>
                )}
                <i aria-hidden="true" className="fas fa-chevron-down" />
            </button>
            {open && (
                <div aria-label="Período" className="pm-panel" role="dialog">
                    <ul>
                        {options.map((preset) => (
                            <li key={preset.label}>
                                <button
                                    aria-pressed={matches(preset.filters)}
                                    onClick={() => apply(preset.filters)}
                                    type="button"
                                >
                                    {preset.label}
                                    {preset.filters.inicio && (
                                        <small>
                                            {shortRange(preset.filters)}
                                        </small>
                                    )}
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="pm-custom">
                        <span>Outro intervalo</span>
                        <div>
                            <input
                                aria-label="Data inicial"
                                max={max}
                                onChange={(event) =>
                                    setStart(event.target.value)
                                }
                                type="date"
                                value={start}
                            />
                            <input
                                aria-label="Data final"
                                max={max}
                                min={start || undefined}
                                onChange={(event) => setEnd(event.target.value)}
                                type="date"
                                value={end}
                            />
                        </div>
                        {reversed && (
                            <p role="alert">
                                A data final precisa ser igual ou depois da
                                inicial.
                            </p>
                        )}
                        <button
                            disabled={reversed || incomplete}
                            onClick={applyRange}
                            type="button"
                        >
                            Aplicar
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

/** Menu de período que filtra a tela pela URL (inicio e fim). */
export default function PeriodFilter({
    filters,
    query = {},
    max,
}: {
    filters: Filters;
    /** Parâmetros da tela que o filtro precisa manter. */
    query?: Record<string, string | number>;
    max?: string;
}) {
    const { errors } = usePage().props;

    function apply({ inicio, fim }: Filters) {
        router.get(
            window.location.pathname,
            {
                ...query,
                ...(inicio ? { inicio } : {}),
                ...(fim ? { fim } : {}),
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    }

    return (
        <div className="db-filter">
            <PeriodMenu filters={filters} max={max} onApply={apply} />
            {errors?.fim && (
                <span className="field-error" role="alert">
                    {errors.fim}
                </span>
            )}
        </div>
    );
}

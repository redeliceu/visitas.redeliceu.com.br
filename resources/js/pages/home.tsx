import { router, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import EnrollmentHighlight from '@/components/visitas/EnrollmentHighlight';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type Unit = { id: number; nome: string };
type Metrics = {
    label: string;
    leads: number;
    appointments: number;
    visits: number;
    sales: number;
    /** Só vem quando a contagem da unidade é a do Sponte. */
    rematriculas: number | null;
};
type Campaign = {
    id: number;
    unidade_id: number;
    unidade: Unit;
    inicio: string | null;
    fim: string | null;
    meta: number | null;
    has_goal: boolean;
    progresso: number | null;
    sales: number | null;
    leads: number;
    appointments: number;
    visits: number;
    expected_sales: number | null;
    pace_difference: number | null;
    pace_status: 'on_track' | 'behind' | 'not_started' | 'outside' | null;
    pace_sales: number | null;
    pace_inicio: string | null;
    pace_fim: string | null;
};
type UnitRow = Metrics & { unit_id: number };
type Filters = { inicio: string | null; fim: string | null };
type Props = {
    filters: Filters;
    auth: Auth;
    units: Unit[];
    selectedUnitId: number | null;
    metrics: Metrics;
    unitRows: UnitRow[];
    sheetEnrollments: Record<number, number>;
    campaigns: Campaign[];
};

const roleLabels = {
    master: 'Gestão geral',
    gestor: 'Gestor de unidade',
    atendimento: 'Atendimento / Vendedor',
};

const isoDate = (date: Date) =>
    [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');

const brDate = (value: string) => value.split('-').reverse().join('/');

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

function periodLabel({ inicio, fim }: Filters): string {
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

function PeriodFilter({
    filters,
    selectedUnitId,
}: {
    filters: Filters;
    selectedUnitId: number | null;
}) {
    const [start, setStart] = useState(filters.inicio ?? '');
    const [end, setEnd] = useState(filters.fim ?? '');
    const { errors } = usePage().props;

    function apply({ inicio, fim }: Filters) {
        setStart(inicio ?? '');
        setEnd(fim ?? '');
        router.get(
            '/',
            {
                ...(selectedUnitId ? { unidade_id: selectedUnitId } : {}),
                ...(inicio ? { inicio } : {}),
                ...(fim ? { fim } : {}),
            },
            { preserveScroll: true, preserveState: true, replace: true },
        );
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        apply({ inicio: start || null, fim: end || null });
    }

    return (
        <div className="db-filter">
            <div
                aria-label="Atalhos de período"
                className="db-segments"
                role="group"
            >
                {presets().map((preset) => {
                    const active =
                        preset.filters.inicio === filters.inicio &&
                        preset.filters.fim === filters.fim;

                    return (
                        <button
                            aria-pressed={active}
                            className={active ? 'active' : undefined}
                            key={preset.label}
                            onClick={() => apply(preset.filters)}
                            type="button"
                        >
                            {preset.label}
                        </button>
                    );
                })}
            </div>
            <form className="db-range" onSubmit={submit}>
                <i aria-hidden="true" className="far fa-calendar" />
                <input
                    aria-label="Data inicial"
                    onChange={(event) => setStart(event.target.value)}
                    type="date"
                    value={start}
                />
                <span aria-hidden="true">até</span>
                <input
                    aria-label="Data final"
                    min={start || undefined}
                    onChange={(event) => setEnd(event.target.value)}
                    type="date"
                    value={end}
                />
                <button type="submit">Aplicar</button>
            </form>
            {errors?.fim && (
                <span className="field-error" role="alert">
                    {errors.fim}
                </span>
            )}
        </div>
    );
}

const decimal = (value: number) => `${value.toFixed(1).replace('.', ',')}%`;

const conversion = (sales: number, visits: number) =>
    visits ? decimal((sales / visits) * 100) : '0,0%';

/** Totais do período como funil: cada etapa com a taxa sobre a anterior. */
function Funnel({ metrics, period }: { metrics: Metrics; period: string }) {
    const steps = [
        {
            label: 'Leads',
            value: metrics.leads,
            icon: 'fa-address-card',
            note: 'entrada do funil',
        },
        {
            label: 'Agendamentos',
            value: metrics.appointments,
            icon: 'fa-calendar-check',
            note: `${conversion(metrics.appointments, metrics.leads)} dos leads`,
        },
        {
            label: 'Visitas',
            value: metrics.visits,
            icon: 'fa-school',
            note: `${conversion(metrics.visits, metrics.appointments)} dos agendamentos`,
        },
        {
            label: 'Matrículas',
            value: metrics.sales,
            icon: 'fa-user-graduate',
            note:
                metrics.rematriculas === null
                    ? `${conversion(metrics.sales, metrics.visits)} das visitas`
                    : 'Sponte · só alunos novos',
        },
    ];
    const max = Math.max(1, ...steps.map((step) => step.value));

    return (
        <section aria-label="Visão geral" className="db-funnel">
            <header>
                <h2>Funil comercial</h2>
                <span>{period}</span>
            </header>
            <ol>
                {steps.map((step) => (
                    <li key={step.label}>
                        <i aria-hidden="true" className={`fas ${step.icon}`} />
                        <span className="db-step-label">{step.label}</span>
                        <strong>{step.value.toLocaleString('pt-BR')}</strong>
                        <span aria-hidden="true" className="db-step-bar">
                            <span
                                style={{
                                    width: `${(step.value / max) * 100}%`,
                                }}
                            />
                        </span>
                        <small>{step.note}</small>
                    </li>
                ))}
            </ol>
        </section>
    );
}

/** Situação do ritmo; a diferença só vem para quem vê os números. */
function Pace({ campaign }: { campaign: Campaign }) {
    const status = campaign.pace_status;
    const view =
        status === 'on_track'
            ? { tone: 'ok', icon: 'fa-circle-check', title: 'Dentro do ritmo' }
            : status === 'behind'
              ? {
                    tone: 'late',
                    icon: 'fa-triangle-exclamation',
                    title: 'Fora do ritmo',
                }
              : {
                    tone: 'idle',
                    icon: 'fa-clock',
                    title:
                        status === 'not_started'
                            ? 'Ainda não iniciou'
                            : status === 'outside'
                              ? 'Fora do período'
                              : campaign.has_goal
                                ? 'Período não definido'
                                : 'Meta não definida',
                };
    const difference = campaign.pace_difference;
    const amount = Math.abs(difference ?? 0);
    const noun = amount === 1 ? 'matrícula' : 'matrículas';

    return (
        <div className={`db-pace is-${view.tone}`}>
            <div className="db-pace-head">
                <div>
                    <small>Ritmo de desempenho</small>
                    <strong>{view.title}</strong>
                    {campaign.pace_inicio && campaign.pace_fim && (
                        <small>
                            {brDate(campaign.pace_inicio)} a{' '}
                            {brDate(campaign.pace_fim)}
                        </small>
                    )}
                    {status === 'outside' && (
                        <small>A campanha não corre nas datas filtradas.</small>
                    )}
                </div>
                <span className="db-pace-badge">
                    <i aria-hidden="true" className={`fas ${view.icon}`} />
                    {view.title}
                </span>
            </div>
            {difference !== null && (
                <div className="db-pace-gap">
                    <small>Diferença para o ritmo esperado</small>
                    <div>
                        <strong>
                            {difference > 0 ? `+${difference}` : difference}
                        </strong>
                        <p>
                            {difference === 0
                                ? 'O desempenho está exatamente no esperado.'
                                : `O desempenho está ${amount} ${noun} ${difference > 0 ? 'acima' : 'abaixo'} do esperado.`}{' '}
                            Realizado: {campaign.pace_sales} · esperado:{' '}
                            {campaign.expected_sales}.
                        </p>
                    </div>
                </div>
            )}
        </div>
    );
}

function UnitCard({
    unit,
    row,
    campaign,
    period,
    showNumbers,
    sheetEnrollments,
}: {
    unit: Unit;
    row: UnitRow | undefined;
    campaign: Campaign | undefined;
    period: string;
    showNumbers: boolean;
    sheetEnrollments: number | undefined;
}) {
    const progress = !campaign
        ? 0
        : showNumbers && campaign.meta && campaign.meta > 0
          ? Math.min(100, ((campaign.sales ?? 0) / campaign.meta) * 100)
          : (campaign.progresso ?? 0);
    const fromSponte = row != null && row.rematriculas !== null;
    const stats: Array<[string, number | string]> = [
        ['Leads', row?.leads ?? 0],
        ['Agendamentos', row?.appointments ?? 0],
        ['Visitas', row?.visits ?? 0],
        // Com o Sponte, matrículas e rematrículas saem em destaque logo acima.
        ...(fromSponte
            ? []
            : [['Matrículas', row?.sales ?? 0] as [string, number]]),
        ['Conversão', conversion(row?.sales ?? 0, row?.visits ?? 0)],
    ];

    return (
        <article className="db-unit">
            <header>
                <h3>{unit.nome}</h3>
                {campaign?.inicio && campaign.fim && (
                    <span>
                        Campanha {brDate(campaign.inicio)} a{' '}
                        {brDate(campaign.fim)}
                    </span>
                )}
            </header>
            <p className="db-caption">{period}</p>
            {row && row.rematriculas !== null && (
                <EnrollmentHighlight
                    matriculas={row.sales}
                    planilha={sheetEnrollments}
                    rematriculas={row.rematriculas}
                />
            )}
            <dl className={`db-unit-stats${fromSponte ? ' is-four' : ''}`}>
                {stats.map(([label, value]) => (
                    <div key={label}>
                        <dt>{label}</dt>
                        <dd>{value}</dd>
                    </div>
                ))}
            </dl>
            {campaign ? (
                <>
                    <div className="db-goal">
                        <div className="db-goal-line">
                            <span>Meta da campanha</span>
                            <strong>
                                {campaign.progresso === null
                                    ? '—'
                                    : showNumbers
                                      ? decimal(progress)
                                      : `${progress}%`}
                            </strong>
                        </div>
                        <div
                            aria-label={`Meta atingida: ${Math.round(progress)}%`}
                            className="db-goal-bar"
                            role="img"
                        >
                            <span style={{ width: `${progress}%` }} />
                        </div>
                        {showNumbers && campaign.meta !== null && (
                            <p>
                                <b>{campaign.sales}</b> de{' '}
                                <b>{campaign.meta}</b> matrículas na campanha
                            </p>
                        )}
                    </div>
                    <Pace campaign={campaign} />
                </>
            ) : (
                <p className="db-unit-empty">Sem campanha configurada.</p>
            )}
        </article>
    );
}

export default function Home({
    filters,
    auth,
    units,
    selectedUnitId,
    metrics,
    unitRows,
    sheetEnrollments,
    campaigns,
}: Props) {
    const user = auth.user;

    if (!user) {
        return null;
    }

    // Vendedor vê só o percentual da meta (D-048, D-049).
    const showNumbers = user.role !== 'atendimento';

    return (
        <VisitLayout
            active="home"
            auth={auth}
            selectedUnitId={selectedUnitId}
            preservedQuery={{
                ...(filters.inicio ? { inicio: filters.inicio } : {}),
                ...(filters.fim ? { fim: filters.fim } : {}),
            }}
            title="Dashboard"
            units={units}
        >
            <div className="es-header">
                <div>
                    <h1>Olá, {user.name}</h1>
                    <div className="es-sub">
                        {roleLabels[user.role]} •{' '}
                        {user.role === 'master'
                            ? 'Acesso geral às unidades'
                            : `Unidades vinculadas: ${user.unidades.map((unit) => unit.nome).join(', ')}`}
                    </div>
                </div>
                <a className="btn btn-secondary" href="/profile">
                    Meu perfil e senha
                </a>
            </div>
            <PeriodFilter filters={filters} selectedUnitId={selectedUnitId} />

            {metrics.rematriculas !== null && (
                <EnrollmentHighlight
                    caption={`Sponte · ${periodLabel(filters)}`}
                    matriculas={metrics.sales}
                    rematriculas={metrics.rematriculas}
                    title="Matrículas e rematrículas"
                />
            )}

            <Funnel metrics={metrics} period={periodLabel(filters)} />

            <div className="db-section-head">
                <h2>Acompanhamento por unidade</h2>
                <p>
                    Os números e o ritmo seguem o filtro de datas; o percentual
                    da meta considera a campanha inteira.
                </p>
            </div>
            <div className="db-units">
                {units
                    .filter(
                        (unit) => !selectedUnitId || unit.id === selectedUnitId,
                    )
                    .map((unit) => (
                        <UnitCard
                            campaign={campaigns.find(
                                (item) => item.unidade_id === unit.id,
                            )}
                            key={unit.id}
                            period={periodLabel(filters)}
                            row={unitRows.find(
                                (item) => item.unit_id === unit.id,
                            )}
                            sheetEnrollments={sheetEnrollments[unit.id]}
                            showNumbers={showNumbers}
                            unit={unit}
                        />
                    ))}
            </div>
            <div className="es-toolbar" style={{ marginTop: '18px' }}>
                <a className="btn btn-primary" href="/leads">
                    <i className="fas fa-address-card" aria-hidden="true" />{' '}
                    Leads
                </a>
                <a className="btn btn-secondary" href="/agendamentos">
                    <i className="fas fa-calendar-check" aria-hidden="true" />{' '}
                    Agendamentos
                </a>
                <a className="btn btn-secondary" href="/visitas">
                    <i className="fas fa-school" aria-hidden="true" /> Visitas
                </a>
                <a className="btn btn-secondary" href="/turmas">
                    <i
                        className="fas fa-table-cells-large"
                        aria-hidden="true"
                    />{' '}
                    Mapa de Turmas
                </a>
                <a className="btn btn-secondary" href="/campanhas">
                    <i className="fas fa-bullseye" aria-hidden="true" /> Metas
                </a>
                <a className="btn btn-secondary" href="/relatorios">
                    <i className="fas fa-file-csv" aria-hidden="true" />{' '}
                    Relatórios
                </a>
                {user.role === 'master' && (
                    <>
                        <a className="btn btn-secondary" href="/painel-gestor">
                            <i className="fas fa-user-tie" aria-hidden="true" />{' '}
                            Painel do gestor
                        </a>
                        <a className="btn btn-secondary" href="/admin/users">
                            Gerenciar usuários
                        </a>
                        <a className="btn btn-secondary" href="/admin/units">
                            Gerenciar unidades
                        </a>
                    </>
                )}
            </div>
        </VisitLayout>
    );
}

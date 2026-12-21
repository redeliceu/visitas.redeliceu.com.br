import { router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import EnrollmentHighlight from '@/components/visitas/EnrollmentHighlight';
import PeriodFilter, { periodLabel } from '@/components/visitas/PeriodFilter';
import type { Filters } from '@/components/visitas/PeriodFilter';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type Unit = { id: number; nome: string };
type View = 'semana' | 'mes';
type Period = {
    tipo: View;
    inicio: string;
    fim: string;
    ate: string;
    parcial: boolean;
    anterior_inicio: string;
    anterior_fim: string;
    nav_anterior: string;
    nav_proximo: string | null;
};
type ShortGoal = {
    meta: number | null;
    realizado: number;
    faltam: number | null;
};
type Week = {
    inicio: string;
    fim: string;
    agendamentos: number;
    por_vir: number;
    anterior_inicio: string;
    anterior_fim: string;
    matriculas_anteriores: number;
    matriculas_na_semana: number;
    rematriculas_na_semana: number | null;
};
type Goal = {
    unidade_id: number;
    unidade: string;
    semana: ShortGoal;
    mes: ShortGoal;
    campanha: {
        inicio: string;
        fim: string;
        meta: number | null;
        realizado: number;
        faltam: number | null;
        progresso: number | null;
        esperado: number | null;
        diferenca: number | null;
        projecao: number | null;
        dias_restantes: number;
        matriculas_por_semana: number | null;
        visitas_por_semana: number | null;
    } | null;
};
type Volumes = {
    leads: number;
    appointments: number;
    visits: number;
    sales: number;
    /** Só vem quando a contagem da unidade é a do Sponte. */
    rematriculas: number | null;
};
type Rate = { feitos: number; total: number };
type ConversionGoals = {
    appointments: number | null;
    visits: number | null;
    sales: number | null;
};
type LeadSources = {
    origens: Array<{ origem: string; total: number }>;
    sem_data: number;
};
type Rates = { agendou: Rate; compareceu: Rate; matriculou: Rate };
type Measure = { segundos: number | null; total: number };
type TimesSummary = {
    total: Measure;
    atendimentos: number;
    atualizado_em: string | null;
    desde: string;
    ate: string;
};
type Seller = Volumes &
    Rates & {
        id: number;
        nome: string;
        unidade: string;
        ativo: boolean;
        retornos_atrasados: number;
        meta: number | null;
        meta_realizado: number;
        progresso: number | null;
        resposta: Measure | null;
    };
type Bucket = Volumes & { inicio: string; fim: string; parcial: boolean };
type Props = {
    auth: Auth;
    units: Unit[];
    selectedUnitId: number | null;
    managerView: boolean;
    filters: Filters;
    period: Period;
    week: Week;
    goals: Goal[];
    overall: Volumes;
    leadSources: LeadSources;
    conversionGoals: ConversionGoals;
    conversionGoalsDiffer: boolean;
    totals: { current: Volumes; previous: Volumes };
    team: Seller[];
    teamTotal: Rates;
    unassigned: { leads: number; appointments: number; visits: number };
    times: TimesSummary;
    trend: Bucket[];
};

/** Abaixo disto a taxa é pouco confiável. */
const SMALL_SAMPLE = 5;

/** Hoje no fuso do navegador, no formato dos campos de data. */
const today = () => new Date().toLocaleDateString('sv-SE');

const METRICS: Array<[Exclude<keyof Volumes, 'rematriculas'>, string]> = [
    ['leads', 'Leads'],
    ['appointments', 'Agendamentos'],
    ['visits', 'Visitas'],
    ['sales', 'Matrículas'],
];

const brDate = (value: string) => value.split('-').reverse().join('/');
const shortDate = (value: string) => brDate(value).slice(0, 5);
const monthName = (value: string, month: 'short' | 'long') =>
    new Date(`${value}T12:00:00`).toLocaleDateString('pt-BR', {
        month,
        ...(month === 'long' ? { year: 'numeric' } : {}),
    });
const percent = ({ feitos, total }: Rate) =>
    total ? Math.round((feitos / total) * 100) : null;
const plural = (value: number, one: string, many: string) =>
    `${value} ${value === 1 ? one : many}`;

function PeriodPicker({
    period,
    query,
}: {
    period: Period;
    /** Unidade, modo gestor e filtro da visão geral. */
    query: Record<string, string | number>;
}) {
    function open(view: View, date: string | null) {
        router.get(
            window.location.pathname,
            {
                ...query,
                periodo: view,
                ...(date ? { data: date } : {}),
            },
            { preserveScroll: true, replace: true },
        );
    }

    const label =
        period.tipo === 'mes'
            ? monthName(period.inicio, 'long')
            : `${shortDate(period.inicio)} a ${brDate(period.fim)}`;

    return (
        <div className="mp-period">
            <div aria-label="Visão" className="db-segments" role="group">
                {(
                    [
                        ['semana', 'Semana'],
                        ['mes', 'Mês'],
                    ] as Array<[View, string]>
                ).map(([view, text]) => (
                    <button
                        aria-pressed={period.tipo === view}
                        className={period.tipo === view ? 'active' : undefined}
                        key={view}
                        onClick={() => open(view, null)}
                        type="button"
                    >
                        {text}
                    </button>
                ))}
            </div>
            <div className="mp-nav">
                <button
                    aria-label="Período anterior"
                    onClick={() => open(period.tipo, period.nav_anterior)}
                    type="button"
                >
                    <i aria-hidden="true" className="fas fa-chevron-left" />
                </button>
                <strong>
                    {label}
                    {period.parcial && <small> em andamento</small>}
                </strong>
                <button
                    aria-label="Próximo período"
                    disabled={!period.nav_proximo}
                    onClick={() => open(period.tipo, period.nav_proximo)}
                    type="button"
                >
                    <i aria-hidden="true" className="fas fa-chevron-right" />
                </button>
            </div>
        </div>
    );
}

/** Uma meta: quanto falta em destaque, barra e o feito. */
function GoalCell({
    label,
    goal,
    detail,
    tag,
}: {
    label: string;
    goal: ShortGoal;
    detail?: string;
    tag?: ReactNode;
}) {
    if (goal.meta === null || goal.faltam === null) {
        return (
            <td className="is-empty" data-label={label}>
                <span>Sem meta</span>
                <small>
                    {plural(goal.realizado, 'matrícula', 'matrículas')}
                </small>
            </td>
        );
    }

    const done = goal.faltam === 0;
    const progress = Math.min(100, (goal.realizado / goal.meta) * 100);

    return (
        <td className={done ? 'is-done' : undefined} data-label={label}>
            <p>
                {done ? (
                    <strong>
                        <i aria-hidden="true" className="fas fa-check" /> Batida
                    </strong>
                ) : (
                    <>
                        <strong>{goal.faltam}</strong>
                        <span>{goal.faltam === 1 ? 'falta' : 'faltam'}</span>
                    </>
                )}
                {tag}
            </p>
            <div aria-hidden="true" className="mp-bar">
                <i style={{ width: `${progress}%` }} />
            </div>
            <small>
                {goal.realizado} de {goal.meta}
                {detail && ` · ${detail}`}
            </small>
        </td>
    );
}

/** Uma linha por unidade, com semana, mês e campanha lado a lado. */
function GoalRow({ goal }: { goal: Goal }) {
    const campaign = goal.campanha;
    const difference = campaign?.diferenca ?? null;
    const weekly = campaign?.matriculas_por_semana;

    return (
        <tr>
            <th scope="row">
                {goal.unidade}
                <small>
                    {campaign
                        ? `Campanha até ${brDate(campaign.fim)}`
                        : 'Sem campanha'}
                </small>
            </th>
            <GoalCell goal={goal.semana} label="Esta semana" />
            <GoalCell goal={goal.mes} label="Este mês" />
            <GoalCell
                detail={
                    weekly
                        ? `precisa de ${weekly} por semana${campaign?.visitas_por_semana ? ` (${campaign.visitas_por_semana} visitas)` : ''}`
                        : undefined
                }
                goal={{
                    meta: campaign?.meta ?? null,
                    realizado: campaign?.realizado ?? 0,
                    faltam: campaign?.faltam ?? null,
                }}
                label="Campanha"
                tag={
                    difference !== null && (
                        <em
                            className={difference >= 0 ? 'ok' : 'late'}
                            title={
                                campaign?.projecao != null
                                    ? `Projeção no fim: ${campaign.projecao}`
                                    : undefined
                            }
                        >
                            <i
                                aria-hidden="true"
                                className={`fas ${difference >= 0 ? 'fa-circle-check' : 'fa-triangle-exclamation'}`}
                            />
                            {difference >= 0
                                ? 'No ritmo'
                                : `${-difference} abaixo do ritmo`}
                        </em>
                    )
                }
            />
        </tr>
    );
}

/** Um número da semana, com ícone e marca-d'água. */
function WeekCard({
    title,
    value,
    detail,
    icon,
    watermark,
    tone,
}: {
    title: string;
    value: number;
    detail: string;
    icon: string;
    watermark: string;
    tone: 'blue' | 'violet';
}) {
    return (
        <div className={`mp-card mp-week-card is-${tone}`}>
            <span aria-hidden="true" className="mp-week-icon">
                <i className={`fas ${icon}`} />
            </span>
            <dl>
                <dt>{title}</dt>
                <dd>{value}</dd>
                <dd className="mp-week-detail">{detail}</dd>
            </dl>
            <i aria-hidden="true" className={`fas ${watermark} mp-watermark`} />
        </div>
    );
}

/** O que está marcado para esta semana e o resultado da anterior. */
function WeekCards({ week }: { week: Week }) {
    return (
        <div className="mp-week">
            <WeekCard
                detail={`${shortDate(week.inicio)} a ${shortDate(week.fim)} · ${week.por_vir} por vir`}
                icon="fa-calendar-days"
                title="Agendamentos nesta semana"
                tone="blue"
                value={week.agendamentos}
                watermark="fa-calendar-days"
            />
            <WeekCard
                detail={`${shortDate(week.anterior_inicio)} a ${shortDate(week.anterior_fim)}`}
                icon="fa-file-lines"
                title="Matrículas na semana passada"
                tone="violet"
                value={week.matriculas_anteriores}
                watermark="fa-users"
            />
        </div>
    );
}

/** Largura (%) de cada divisa do funil, do topo à base. */
const FUNNEL_SHAPE = [100, 74, 59, 46, 34];

const SOURCE_LABELS: Record<string, string> = {
    'Planilha Google': 'planilha Google',
    Manual: 'cadastro no sistema',
    API: 'formulários (API)',
    'Importação histórica': 'importação histórica',
};

const share = (part: number, whole: number) =>
    whole
        ? `${((part / whole) * 100).toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`
        : '—';

/** Acumulado da unidade em funil, com a legenda do que cada etapa conta. */
function OverallFunnel({
    overall,
    sources,
    goals,
    goalsDiffer,
}: {
    overall: Volumes;
    sources: LeadSources;
    goals: ConversionGoals;
    goalsDiffer: boolean;
}) {
    return (
        <>
            <ol className="mp-funnel">
                {METRICS.map(([key, label], index) => {
                    const top = (100 - FUNNEL_SHAPE[index]) / 2;
                    const bottom = (100 - FUNNEL_SHAPE[index + 1]) / 2;
                    const previous = index ? overall[METRICS[index - 1][0]] : 0;
                    const goal = key === 'leads' ? null : goals[key];
                    // Compara com a mesma casa decimal que aparece na tela.
                    const reached =
                        goal !== null &&
                        previous > 0 &&
                        Math.round((overall[key] / previous) * 1000) / 10 >=
                            goal;

                    return (
                        <li key={key}>
                            <div
                                className="mp-funnel-step"
                                style={{
                                    clipPath: `polygon(${top}% 0, ${100 - top}% 0, ${100 - bottom}% 100%, ${bottom}% 100%)`,
                                }}
                            >
                                <span>{label}</span>
                                <strong>
                                    {overall[key].toLocaleString('pt-BR')}
                                </strong>
                            </div>
                            {index === 0 ? (
                                <p>
                                    <small>Topo do funil</small>
                                </p>
                            ) : (
                                <p>
                                    <b>
                                        {share(overall[key], previous)}
                                        {goal !== null && previous > 0 && (
                                            <em
                                                className={
                                                    reached ? 'ok' : 'late'
                                                }
                                            >
                                                meta{' '}
                                                {goal.toLocaleString('pt-BR')}%{' '}
                                                <i
                                                    aria-label={
                                                        reached
                                                            ? 'atingida'
                                                            : 'não atingida'
                                                    }
                                                    className={`fas ${reached ? 'fa-check' : 'fa-xmark'}`}
                                                    role="img"
                                                />
                                            </em>
                                        )}
                                    </b>
                                    <small>
                                        {share(overall[key], overall.leads)} do
                                        total
                                    </small>
                                </p>
                            )}
                        </li>
                    );
                })}
            </ol>
            <div className="mp-legend">
                <p>
                    <b>Leads:</b> todos os contatos das famílias com data de
                    entrada
                    {sources.origens.length > 0 &&
                        ` (${sources.origens
                            .map(
                                (item) =>
                                    `${item.total.toLocaleString('pt-BR')} de ${SOURCE_LABELS[item.origem] ?? item.origem}`,
                            )
                            .join(', ')})`}
                    .
                    {sources.sem_data > 0 &&
                        ` ${plural(sources.sem_data, 'lead sem data fica', 'leads sem data ficam')} de fora.`}
                </p>
                <p>
                    <b>Agendamentos:</b> registros do sistema com data no
                    período, em qualquer situação. <b>Visitas:</b> linhas da
                    planilha com "Data Visita" no período, em qualquer status;
                    mesma família na mesma data conta 1.{' '}
                    {overall.rematriculas === null ? (
                        <>
                            <b>Matrículas:</b> visitas matriculadas e leads
                            marcados como "Matriculado".
                        </>
                    ) : (
                        <>
                            <b>Matrículas:</b> alunos novos em Pré Matrícula no
                            Sponte. Rematrículas ficam fora do funil, no
                            destaque do topo. Os números por vendedor são os do
                            sistema.
                        </>
                    )}
                </p>
                {goalsDiffer && (
                    <p>
                        As unidades têm metas de conversão diferentes: escolha
                        uma no topo para compará-las.
                    </p>
                )}
            </div>
        </>
    );
}

/** Números do período com a evolução em miniatura ao lado. */
function Totals({
    totals,
    trend,
    view,
}: {
    totals: Props['totals'];
    trend: Bucket[];
    view: View;
}) {
    const metrics: Array<[keyof Volumes, string]> =
        totals.current.rematriculas === null
            ? METRICS
            : [...METRICS, ['rematriculas', 'Rematrículas']];

    return (
        <dl className={`mp-totals${metrics.length > 4 ? ' is-five' : ''}`}>
            {metrics.map(([key, label]) => {
                const current = totals.current[key] ?? 0;
                const previous = totals.previous[key] ?? 0;
                const values = trend.map((item) => item[key] ?? 0);
                const change = current - previous;
                const max = Math.max(1, ...values);

                return (
                    <div key={key}>
                        <dt>{label}</dt>
                        <dd>
                            {current}
                            {change !== 0 && (
                                <small
                                    className={
                                        change > 0
                                            ? 'up'
                                            : change < 0
                                              ? 'down'
                                              : undefined
                                    }
                                    title={`Antes: ${previous}`}
                                >
                                    {change > 0 ? `+${change}` : change}
                                </small>
                            )}
                        </dd>
                        <dd
                            aria-label={`Evolução: ${values.join(', ')}`}
                            className="mp-spark"
                            role="img"
                        >
                            {trend.map((item) => (
                                <i
                                    className={
                                        item.parcial ? 'is-partial' : undefined
                                    }
                                    key={item.inicio}
                                    style={{
                                        height: `${Math.max(6, ((item[key] ?? 0) / max) * 100)}%`,
                                    }}
                                    title={`${view === 'mes' ? monthName(item.inicio, 'long') : `${shortDate(item.inicio)} a ${shortDate(item.fim)}`}: ${item[key] ?? 0}`}
                                />
                            ))}
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}

function RateCell({ label, rate }: { label: string; rate: Rate }) {
    const value = percent(rate);
    const few = rate.total > 0 && rate.total < SMALL_SAMPLE;

    return (
        <td
            className={few ? 'mp-few' : undefined}
            data-label={label}
            title={few ? 'Poucos dados' : undefined}
        >
            <b>{value === null ? '—' : `${value}%`}</b>
            {value !== null && (
                <small>
                    {rate.feitos}/{rate.total}
                    {few && '*'}
                </small>
            )}
        </td>
    );
}

/** Tempo útil legível: "<1 min", "12 min", "3h05". */
function duration(seconds: number) {
    const minutes = Math.round(seconds / 60);

    if (minutes < 1) {
        return '<1 min';
    }

    return minutes < 60
        ? `${minutes} min`
        : `${Math.floor(minutes / 60)}h${String(minutes % 60).padStart(2, '0')}`;
}

function ReplyCell({ measure }: { measure: Measure | null }) {
    const value = measure?.segundos ?? null;
    const total = measure?.total ?? 0;
    const few = value !== null && total < SMALL_SAMPLE;

    return (
        <td
            className={few ? 'mp-few' : undefined}
            data-label="1ª resposta"
            title={few ? 'Poucos dados' : undefined}
        >
            <b>{value === null ? '—' : duration(value)}</b>
            {value !== null && (
                <small>
                    {plural(total, 'conversa', 'conversas')}
                    {few && '*'}
                </small>
            )}
        </td>
    );
}

const dateTime = (value: string) =>
    new Date(value).toLocaleString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'America/Sao_Paulo',
    });

function Team({
    team,
    total,
    totals,
    unassigned,
    showUnit,
    times,
}: {
    team: Seller[];
    total: Rates;
    totals: Volumes;
    unassigned: Props['unassigned'];
    showUnit: boolean;
    times: TimesSummary;
}) {
    // Sem coleta da SellFlux as colunas de tempo ficariam só com traços.
    const showTimes = times.atendimentos > 0;

    if (team.length === 0) {
        return <p className="db-unit-empty">Nenhum vendedor nesta unidade.</p>;
    }

    const missing = [
        unassigned.leads && plural(unassigned.leads, 'lead', 'leads'),
        unassigned.appointments &&
            plural(unassigned.appointments, 'agendamento', 'agendamentos'),
        unassigned.visits && plural(unassigned.visits, 'visita', 'visitas'),
    ].filter(Boolean);

    return (
        <>
            <div className="mp-table-wrap">
                <table className="mp-team">
                    <thead>
                        <tr>
                            <th>Vendedor</th>
                            <th>Leads</th>
                            <th title="Dos leads do período, quantos agendaram">
                                Agendou
                            </th>
                            <th title="Dos agendamentos até hoje, quantos compareceram">
                                Compareceu
                            </th>
                            <th title="Das visitas do período, quantas viraram matrícula">
                                Matriculou
                            </th>
                            <th>Matrículas</th>
                            {showTimes && (
                                <th title="Tempo útil até uma pessoa responder o cliente (mediana)">
                                    1ª resposta
                                </th>
                            )}
                            <th title="Retornos atrasados hoje">Atrasados</th>
                            <th>Meta</th>
                        </tr>
                    </thead>
                    <tbody>
                        {team.map((seller) => (
                            <tr key={seller.id}>
                                <th scope="row">
                                    {seller.nome}
                                    {showUnit && (
                                        <small>{seller.unidade}</small>
                                    )}
                                    {!seller.ativo && <small>Inativo</small>}
                                </th>
                                <td data-label="Leads">
                                    <b>{seller.leads}</b>
                                </td>
                                <RateCell
                                    label="Agendou"
                                    rate={seller.agendou}
                                />
                                <RateCell
                                    label="Compareceu"
                                    rate={seller.compareceu}
                                />
                                <RateCell
                                    label="Matriculou"
                                    rate={seller.matriculou}
                                />
                                <td data-label="Matrículas">
                                    <b>{seller.sales}</b>
                                </td>
                                {showTimes && (
                                    <ReplyCell measure={seller.resposta} />
                                )}
                                <td data-label="Retornos atrasados">
                                    <b
                                        className={
                                            seller.retornos_atrasados
                                                ? 'mp-late'
                                                : undefined
                                        }
                                    >
                                        {seller.retornos_atrasados}
                                    </b>
                                </td>
                                <td data-label="Meta">
                                    {seller.meta === null ? (
                                        <small>Sem meta</small>
                                    ) : (
                                        <>
                                            <b>{seller.progresso}%</b>
                                            <small>
                                                {seller.meta_realizado} de{' '}
                                                {seller.meta}
                                            </small>
                                        </>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row">Total</th>
                            <td data-label="Leads">
                                <b>{totals.leads}</b>
                            </td>
                            <RateCell label="Agendou" rate={total.agendou} />
                            <RateCell
                                label="Compareceu"
                                rate={total.compareceu}
                            />
                            <RateCell
                                label="Matriculou"
                                rate={total.matriculou}
                            />
                            <td data-label="Matrículas">
                                <b>{totals.sales}</b>
                            </td>
                            {showTimes && <ReplyCell measure={times.total} />}
                            <td />
                            <td />
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p className="mp-note">
                Taxas sobre os registros do próprio período; podem subir nos
                próximos dias. * Poucos dados (menos de {SMALL_SAMPLE}).
                {missing.length > 0 && ` Sem vendedor: ${missing.join(', ')}.`}
            </p>
            <p className="mp-note">
                {showTimes ? (
                    <>
                        1ª resposta pela SellFlux, em horas úteis (seg. a sex.,
                        8h às 18h) e sem contar robôs. Atendimentos abertos de{' '}
                        {shortDate(times.desde)} a {shortDate(times.ate)}. O
                        total inclui quem não está associado a um vendedor.
                        {times.atualizado_em &&
                            ` Atualizado em ${dateTime(times.atualizado_em)}.`}
                    </>
                ) : (
                    'Sem dados de resposta da SellFlux neste período.'
                )}
            </p>
        </>
    );
}

export default function ManagerPanel({
    auth,
    units,
    selectedUnitId,
    managerView,
    filters,
    period,
    week,
    goals,
    overall,
    leadSources,
    conversionGoals,
    conversionGoalsDiffer,
    totals,
    team,
    teamTotal,
    unassigned,
    times,
    trend,
}: Props) {
    if (!auth.user) {
        return null;
    }

    const screen: Record<string, string | number> = {
        ...(selectedUnitId ? { unidade_id: selectedUnitId } : {}),
        ...(managerView ? { como: 'gestor' } : {}),
    };
    const overallQuery: Record<string, string> = {
        ...(filters.inicio ? { inicio: filters.inicio } : {}),
        ...(filters.fim ? { fim: filters.fim } : {}),
    };
    const performanceQuery = { periodo: period.tipo, data: period.inicio };
    const filtered = Boolean(filters.inicio || filters.fim);

    return (
        <VisitLayout
            active="home"
            auth={auth}
            managerView={managerView}
            preservedQuery={{
                ...performanceQuery,
                ...overallQuery,
                ...(managerView ? { como: 'gestor' } : {}),
            }}
            selectedUnitId={selectedUnitId}
            title="Painel do gestor"
            units={units}
        >
            <PeriodFilter
                filters={filters}
                max={today()}
                query={{ ...screen, ...performanceQuery }}
            />

            {overall.rematriculas !== null && (
                <EnrollmentHighlight
                    caption={`Sponte · ${filtered ? periodLabel(filters) : 'até hoje'}`}
                    matriculas={overall.sales}
                    notes={
                        filtered
                            ? undefined
                            : {
                                  matriculas: `${week.matriculas_na_semana} nesta semana`,
                                  rematriculas: `${week.rematriculas_na_semana ?? 0} nesta semana`,
                              }
                    }
                    rematriculas={overall.rematriculas}
                    title="Matrículas e rematrículas"
                />
            )}

            <WeekCards week={week} />

            <section className="mp-card mp-goal-card">
                <header>
                    <h2>
                        <i aria-hidden="true" className="fas fa-chart-column" />
                        O que falta em matrículas
                    </h2>
                </header>
                <table className="mp-left">
                    <thead>
                        <tr>
                            <th scope="col">Unidade</th>
                            <th scope="col">Esta semana</th>
                            <th scope="col">Este mês</th>
                            <th scope="col">Campanha</th>
                        </tr>
                    </thead>
                    <tbody>
                        {goals.map((goal) => (
                            <GoalRow goal={goal} key={goal.unidade_id} />
                        ))}
                    </tbody>
                </table>
            </section>

            <section className="mp-card">
                <header>
                    <h2>
                        Visão geral <small>{periodLabel(filters)}</small>
                    </h2>
                </header>
                <OverallFunnel
                    goals={conversionGoals}
                    goalsDiffer={conversionGoalsDiffer}
                    overall={overall}
                    sources={leadSources}
                />
            </section>

            <section className="mp-card">
                <header>
                    <h2>
                        Desempenho{' '}
                        <small
                            title={`Comparado com ${brDate(period.anterior_inicio)} a ${brDate(period.anterior_fim)}`}
                        >
                            vs. período anterior
                        </small>
                    </h2>
                    <PeriodPicker
                        period={period}
                        query={{ ...screen, ...overallQuery }}
                    />
                </header>
                <Totals totals={totals} trend={trend} view={period.tipo} />
                <Team
                    showUnit={!selectedUnitId && units.length > 1}
                    team={team}
                    times={times}
                    total={teamTotal}
                    totals={totals.current}
                    unassigned={unassigned}
                />
            </section>
        </VisitLayout>
    );
}

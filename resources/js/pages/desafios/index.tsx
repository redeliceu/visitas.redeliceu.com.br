import { useForm, usePoll } from '@inertiajs/react';
import {
    ArrowRight,
    CalendarDays,
    Flag,
    Gift,
    Rocket,
    Sparkles,
    Target,
    Trophy,
    Users,
    Zap,
} from 'lucide-react';
import {
    AnimatePresence,
    motion,
    MotionConfig,
    useReducedMotion,
} from 'motion/react';
import type { FormEvent } from 'react';
import { useMemo, useState } from 'react';
import type { TickerItem } from '@/components/desafios/arena';
import {
    ClockBlocks,
    GoldBar,
    RaceTrack,
    ReactionBar,
    Starfield,
    Ticker,
    useVictory,
    VictoryOverlay,
} from '@/components/desafios/arena';
import type { Challenge, Reaction } from '@/components/desafios/shared';
import {
    featuredChallenge,
    formatDate,
    Emoji,
    goalHits,
    medalColors,
    medalEmojis,
    ModeChip,
    pointsLabel,
    relativeTime,
    scoringRule,
    StatusChip,
    todayInBrasilia,
    useClock,
} from '@/components/desafios/shared';
import RecordModal, { Field } from '@/components/visitas/RecordModal';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type RankingRow = {
    unidade_id: number;
    nome: string;
    pontos: number;
    vitorias: number;
    posicao: number;
};
type FeedItem = {
    key: string;
    unidade: string;
    texto: string;
    desafio: string;
    em: string;
};
type CrewMember = {
    vendedor_id: number;
    nome: string;
    unidade: string;
    matriculas: number | null;
    /** Em relação ao primeiro da semana. */
    percentual: number;
    sequencia: number;
    posicao: number;
    empate: boolean;
    ultima_matricula: string | null;
};
type Props = {
    auth: Auth;
    units: Array<{ id: number; nome: string }>;
    selectedUnitId: number | null;
    challenges: Challenge[];
    finished: Challenge[];
    ranking: RankingRow[];
    month: string;
    feed: FeedItem[];
    crew: CrewMember[];
    crewCounts: Record<string, number>;
    reactions: Record<string, Reaction[]>;
    reactionTotals: Record<string, number>;
    canManage: boolean;
    tipos: Record<string, string>;
    goals: Goal[];
};
type Periodo = 'hoje' | 'semana' | 'mes' | 'campanha' | 'datas';
type Goal = {
    unidade_id: number;
    nome: string;
    semanal: number | null;
    mensal: number | null;
    geral: number | null;
    geral_inicio: string | null;
    geral_fim: string | null;
};
type NewChallenge = {
    modo: 'individual' | 'geral';
    tipo: string;
    titulo: string;
    alvo: string;
    inicio: string;
    fim: string;
    pontos: string;
    premio: string;
    referencia: Periodo;
    metas: Record<string, string>;
    metrica: Metrica;
    por_vendedor: boolean;
    disputa: Disputa;
    retroativo: boolean;
};
type Metrica = 'matriculas' | 'visitas';
type Disputa =
    | 'matriculas'
    | 'visitas'
    | 'conv_visita_matricula'
    | 'conv_lead_visita';

/** O que o vendedor disputa quando a missão considera vendedores. */
const disputas: Array<[Disputa, string]> = [
    ['matriculas', 'Mais matrículas'],
    ['visitas', 'Mais visitas'],
    ['conv_visita_matricula', 'Conversão de visitas em matrícula'],
    ['conv_lead_visita', 'Conversão de leads em visitas'],
];

/** O que a missão individual avalia; as metas cadastradas valem só para matrículas. */
const metricas: Array<[Metrica, string, string]> = [
    ['matriculas', 'Matrículas', 'matrículas'],
    ['visitas', 'Visitas', 'visitas'],
];

const tipoHints: Record<string, string> = {
    corrida:
        'Quem chegar primeiro ao número de matrículas vence. Use 1 para "quem faz a próxima matrícula".',
    mais_matriculas: 'Vence a unidade com mais matrículas no período.',
    mais_visitas: 'Vence a unidade com mais visitas realizadas no período.',
    melhor_vendedor:
        'Ranking de vendedores por matrículas. Vale destaque, não pontua unidade.',
    conversao_visita_matricula:
        'Vence quem mais converte visitas em matrícula (visitas do período que viraram matrícula). A taxa aparece ao lado do volume.',
    conversao_lead_visita:
        'Vence quem mais converte leads em visitas (leads do período que viraram visita). A taxa aparece ao lado do volume.',
};

function isoDate(date: Date): string {
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}

/**
 * Datas do período. Sem retroativo começa hoje (conta a partir do lançamento);
 * com retroativo começa no início do período: segunda, dia 1º ou início da campanha.
 */
function periodDates(
    periodo: Periodo,
    goals: Goal[] = [],
    retroativo = false,
): { inicio: string; fim: string } {
    const today = todayInBrasilia();
    const start = new Date(today);
    const end = new Date(today);
    if (periodo === 'semana') {
        end.setDate(today.getDate() + ((6 - today.getDay() + 7) % 7));
        start.setDate(today.getDate() - ((today.getDay() + 6) % 7));
    }
    if (periodo === 'mes') {
        end.setMonth(today.getMonth() + 1, 0);
        start.setDate(1);
    }
    if (periodo === 'campanha') {
        const pick = (field: 'geral_inicio' | 'geral_fim') =>
            goals
                .map((goal) => goal[field])
                .filter((value): value is string => Boolean(value))
                .sort();
        const starts = pick('geral_inicio');
        const ends = pick('geral_fim');
        end.setMonth(today.getMonth() + 1, 0);
        start.setDate(1);

        return {
            inicio: retroativo ? (starts[0] ?? isoDate(start)) : isoDate(today),
            fim: ends[ends.length - 1] ?? isoDate(end),
        };
    }

    return {
        inicio: isoDate(retroativo ? start : today),
        fim: isoDate(end),
    };
}

/** Meta de cada escola conforme a base escolhida (semanal, mensal ou campanha). */
function goalsFor(periodo: Periodo, goals: Goal[]): Record<string, string> {
    const pick = (goal: Goal): number | null =>
        periodo === 'semana'
            ? goal.semanal
            : periodo === 'mes'
              ? goal.mensal
              : periodo === 'campanha'
                ? goal.geral
                : null;

    return Object.fromEntries(
        goals.map((goal) => {
            const meta = pick(goal);

            return [String(goal.unidade_id), meta ? String(meta) : ''];
        }),
    );
}

function isoWeek(date: Date): number {
    const day = new Date(
        Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()),
    );
    const weekday = day.getUTCDay() || 7;
    day.setUTCDate(day.getUTCDate() + 4 - weekday);
    const yearStart = new Date(Date.UTC(day.getUTCFullYear(), 0, 1));

    return Math.ceil(
        ((day.getTime() - yearStart.getTime()) / 86400000 + 1) / 7,
    );
}

function NewChallengeModal({
    tipos,
    goals,
    onClose,
    onEditGoals,
}: {
    tipos: Record<string, string>;
    goals: Goal[];
    onClose: () => void;
    onEditGoals: () => void;
}) {
    const [periodo, setPeriodo] = useState<Periodo>('semana');
    const form = useForm<NewChallenge>({
        modo: 'individual',
        tipo: 'meta_unidade',
        titulo: '',
        alvo: '1',
        ...periodDates('semana'),
        pontos: '3',
        premio: '',
        referencia: 'semana',
        metas: goalsFor('semana', goals),
        metrica: 'matriculas',
        por_vendedor: false,
        disputa: 'matriculas',
        retroativo: false,
    });
    const metricaNome =
        metricas.find(([value]) => value === form.data.metrica)?.[2] ??
        'matrículas';
    const individual = form.data.modo === 'individual';
    const participants = Object.values(form.data.metas).filter(
        (meta) => Number(meta) > 0,
    ).length;

    function choosePeriod(next: Periodo) {
        setPeriodo(next);
        form.setData((data) => ({
            ...data,
            referencia: next,
            ...(next !== 'datas'
                ? periodDates(next, goals, data.retroativo)
                : {}),
            ...(data.modo === 'individual' &&
            data.metrica === 'matriculas' &&
            next !== 'datas'
                ? { metas: goalsFor(next, goals) }
                : {}),
        }));
    }

    function toggleRetroactive(retroativo: boolean) {
        form.clearErrors('inicio', 'fim');
        form.setData((data) => ({
            ...data,
            retroativo,
            ...(periodo !== 'datas'
                ? periodDates(periodo, goals, retroativo)
                : {}),
        }));
    }

    function chooseMetric(metrica: Metrica) {
        form.clearErrors('metas');
        form.setData((data) => ({
            ...data,
            metrica,
            metas:
                metrica === 'matriculas'
                    ? goalsFor(periodo, goals)
                    : goalsFor('datas', goals),
        }));
    }

    function chooseMode(modo: NewChallenge['modo']) {
        setPeriodo('semana');
        form.clearErrors();
        form.setData((data) => ({
            ...data,
            modo,
            tipo: modo === 'individual' ? 'meta_unidade' : 'corrida',
            alvo: '1',
            titulo: '',
            referencia: 'semana',
            ...periodDates('semana', goals, data.retroativo),
            metas: goalsFor('semana', goals),
            metrica: 'matriculas',
            por_vendedor: false,
            disputa: 'matriculas',
        }));
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            metas: data.modo === 'individual' ? data.metas : undefined,
            metrica: data.modo === 'individual' ? data.metrica : undefined,
            disputa:
                data.modo === 'individual' && data.por_vendedor
                    ? data.disputa
                    : undefined,
        }));
        form.post('/desafios', { onSuccess: onClose });
    }

    const periods: Array<[Periodo, string]> = individual
        ? [
              ['semana', 'Esta semana'],
              ['mes', 'Este mês'],
              ['campanha', 'Campanha'],
              ['datas', 'Escolher datas'],
          ]
        : [
              ['hoje', 'Hoje'],
              ['semana', 'Esta semana'],
              ['mes', 'Este mês'],
              ['datas', 'Escolher datas'],
          ];

    const shortDate = (value: string) =>
        value.split('-').reverse().slice(0, 2).join('/');
    const pointsHint: Record<string, string> = {
        '1': 'só o 1º lugar',
        '3': '1º 3 · 2º 2 · 3º 1',
        '5': '1º 5 · 2º 3 · 3º 1',
    };

    return (
        <RecordModal
            className="mm-modal mm-new-mission"
            onClose={onClose}
            onSubmit={submit}
            processing={form.processing}
            submitLabel="Lançar missão"
            title="Nova missão"
        >
            <div className="mm-mode-picker" role="radiogroup">
                <button
                    aria-checked={individual}
                    className={individual ? 'active' : ''}
                    onClick={() => chooseMode('individual')}
                    role="radio"
                    type="button"
                >
                    <Target size={18} />
                    <span>
                        <strong>Individual</strong>
                        <small>Cada escola contra a própria meta</small>
                    </span>
                </button>
                <button
                    aria-checked={!individual}
                    className={!individual ? 'active' : ''}
                    onClick={() => chooseMode('geral')}
                    role="radio"
                    type="button"
                >
                    <Users size={18} />
                    <span>
                        <strong>Geral</strong>
                        <small>Escolas disputam entre si</small>
                    </span>
                </button>
            </div>

            <section className="mm-sec">
                <h3 className="mm-sec-title">
                    {individual ? 'O que conta' : 'Tipo de disputa'}
                </h3>
                {individual ? (
                    <div className="mm-segmented" role="radiogroup">
                        {metricas.map(([value, label]) => (
                            <button
                                aria-checked={form.data.metrica === value}
                                className={
                                    form.data.metrica === value ? 'active' : ''
                                }
                                key={value}
                                onClick={() => chooseMetric(value)}
                                role="radio"
                                type="button"
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                ) : (
                    <>
                        <div className="mm-inline">
                            <select
                                aria-label="Tipo de disputa"
                                value={form.data.tipo}
                                onChange={(event) =>
                                    form.setData('tipo', event.target.value)
                                }
                            >
                                {Object.entries(tipos)
                                    .filter(
                                        ([value]) =>
                                            value !== 'meta_unidade' &&
                                            value !== 'melhor_vendedor',
                                    )
                                    .map(([value, label]) => (
                                        <option key={value} value={value}>
                                            {label}
                                        </option>
                                    ))}
                            </select>
                            {form.data.tipo === 'corrida' && (
                                <label className="mm-inline-field">
                                    até
                                    <input
                                        aria-label="Meta de matrículas da corrida"
                                        min={1}
                                        max={500}
                                        type="number"
                                        value={form.data.alvo}
                                        onChange={(event) =>
                                            form.setData(
                                                'alvo',
                                                event.target.value,
                                            )
                                        }
                                    />
                                    matrículas
                                </label>
                            )}
                        </div>
                        <small className="mm-hint">
                            {tipoHints[form.data.tipo]}
                        </small>
                    </>
                )}
                <label className="mm-check">
                    <input
                        checked={form.data.por_vendedor}
                        onChange={(event) =>
                            form.setData('por_vendedor', event.target.checked)
                        }
                        type="checkbox"
                    />
                    Considerar vendedores
                </label>
                {form.data.por_vendedor && (
                    <small className="mm-hint">
                        {individual
                            ? 'A meta e os pontos de cada escola não mudam; a missão mostra o vendedor que mais se destaca em cada escola.'
                            : 'Os vendedores disputam entre si e a unidade do vendedor campeão leva os pontos.'}
                    </small>
                )}
                {individual && form.data.por_vendedor && (
                    <select
                        aria-label="O que o vendedor disputa"
                        value={form.data.disputa}
                        onChange={(event) =>
                            form.setData(
                                'disputa',
                                event.target.value as Disputa,
                            )
                        }
                    >
                        {disputas.map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </select>
                )}
                {(form.errors.tipo ??
                    form.errors.alvo ??
                    form.errors.metrica) && (
                    <span className="field-error">
                        {form.errors.tipo ??
                            form.errors.alvo ??
                            form.errors.metrica}
                    </span>
                )}
            </section>

            <section className="mm-sec">
                <h3 className="mm-sec-title">Período</h3>
                <div className="mm-segmented" role="radiogroup">
                    {periods.map(([value, label]) => (
                        <button
                            aria-checked={periodo === value}
                            className={periodo === value ? 'active' : ''}
                            key={value}
                            onClick={() => choosePeriod(value)}
                            role="radio"
                            type="button"
                        >
                            {label}
                        </button>
                    ))}
                </div>
                {periodo === 'datas' && (
                    <div className="mm-two">
                        <label>
                            Início
                            <input
                                type="date"
                                value={form.data.inicio}
                                onChange={(event) =>
                                    form.setData('inicio', event.target.value)
                                }
                            />
                        </label>
                        <label>
                            Fim
                            <input
                                type="date"
                                value={form.data.fim}
                                onChange={(event) =>
                                    form.setData('fim', event.target.value)
                                }
                            />
                        </label>
                    </div>
                )}
                <div className="mm-period-line">
                    <span className="mm-hint">
                        <CalendarDays size={13} /> {shortDate(form.data.inicio)}{' '}
                        a {shortDate(form.data.fim)}
                        {form.data.retroativo
                            ? ' · conta desde 00:00 do início'
                            : ' · conta a partir do lançamento'}
                    </span>
                    <label className="mm-check">
                        <input
                            checked={form.data.retroativo}
                            onChange={(event) =>
                                toggleRetroactive(event.target.checked)
                            }
                            type="checkbox"
                        />
                        Contar retroativo
                    </label>
                </div>
                {(form.errors.inicio || form.errors.fim) && (
                    <span className="field-error">
                        {form.errors.inicio ?? form.errors.fim}
                    </span>
                )}
            </section>

            {individual && (
                <section className="mm-sec">
                    <div className="mm-sec-head">
                        <h3 className="mm-sec-title">Meta de {metricaNome}</h3>
                        <button
                            className="mm-link"
                            onClick={onEditGoals}
                            type="button"
                        >
                            <Target size={13} /> Editar metas
                        </button>
                    </div>
                    {goals.length === 0 ? (
                        <small className="mm-hint">
                            Não há escolas ativas.
                        </small>
                    ) : (
                        <ul className="mm-goal-list">
                            {goals.map((goal) => (
                                <li key={goal.unidade_id}>
                                    <span title={goal.nome}>{goal.nome}</span>
                                    <input
                                        aria-label={`Meta de ${goal.nome}`}
                                        min={0}
                                        max={100000}
                                        placeholder="—"
                                        type="number"
                                        value={
                                            form.data.metas[
                                                String(goal.unidade_id)
                                            ] ?? ''
                                        }
                                        onChange={(event) =>
                                            form.setData('metas', {
                                                ...form.data.metas,
                                                [String(goal.unidade_id)]:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    <small className="mm-hint">
                        {participants} de {goals.length} escolas participam · em
                        branco fica fora
                    </small>
                    {form.errors.metas && (
                        <span className="field-error">{form.errors.metas}</span>
                    )}
                </section>
            )}

            <section className="mm-sec">
                <h3 className="mm-sec-title">Pontos</h3>
                <div className="mm-points">
                    <div className="mm-segmented" role="radiogroup">
                        {['1', '3', '5'].map((value) => (
                            <button
                                aria-checked={form.data.pontos === value}
                                className={
                                    form.data.pontos === value ? 'active' : ''
                                }
                                key={value}
                                onClick={() => form.setData('pontos', value)}
                                role="radio"
                                type="button"
                            >
                                {value} {value === '1' ? 'pt' : 'pts'}
                            </button>
                        ))}
                    </div>
                    <small className="mm-hint">
                        {individual
                            ? 'para cada escola que bater a meta'
                            : pointsHint[form.data.pontos]}
                    </small>
                </div>
            </section>

            <section className="mm-sec mm-two">
                <Field error={form.errors.titulo} label="Nome (opcional)">
                    <input
                        maxLength={120}
                        placeholder="Automático"
                        value={form.data.titulo}
                        onChange={(event) =>
                            form.setData('titulo', event.target.value)
                        }
                    />
                </Field>
                <Field error={form.errors.premio} label="Prêmio (opcional)">
                    <input
                        maxLength={160}
                        placeholder="Ex.: café da manhã"
                        value={form.data.premio}
                        onChange={(event) =>
                            form.setData('premio', event.target.value)
                        }
                    />
                </Field>
            </section>
        </RecordModal>
    );
}

type GoalsForm = {
    metas: Array<{ unidade_id: number; semanal: string; mensal: string }>;
};

function GoalsModal({
    goals,
    onClose,
}: {
    goals: Goal[];
    onClose: () => void;
}) {
    const form = useForm<GoalsForm>({
        metas: goals.map((goal) => ({
            unidade_id: goal.unidade_id,
            semanal: goal.semanal ? String(goal.semanal) : '',
            mensal: goal.mensal ? String(goal.mensal) : '',
        })),
    });

    function update(index: number, field: 'semanal' | 'mensal', value: string) {
        form.setData(
            'metas',
            form.data.metas.map((row, i) =>
                i === index ? { ...row, [field]: value } : row,
            ),
        );
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.put('/desafios/metas', {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    const firstError = Object.values(form.errors)[0];

    return (
        <RecordModal
            className="mm-modal"
            onClose={onClose}
            onSubmit={submit}
            processing={form.processing}
            submitLabel="Salvar metas"
            title="Metas das escolas"
        >
            <p className="mm-hint">
                Metas de matrículas usadas nas missões individuais. A meta geral
                vem da campanha vigente de cada escola (tela Campanhas). Mudar
                aqui não altera missões já lançadas.
            </p>
            <table className="mm-goal-table">
                <thead>
                    <tr>
                        <th>Escola</th>
                        <th>Semanal</th>
                        <th>Mensal</th>
                        <th>Geral</th>
                    </tr>
                </thead>
                <tbody>
                    {goals.map((goal, index) => (
                        <tr key={goal.unidade_id}>
                            <td>{goal.nome}</td>
                            <td>
                                <input
                                    aria-label={`Meta semanal de ${goal.nome}`}
                                    min={0}
                                    max={100000}
                                    placeholder="—"
                                    type="number"
                                    value={
                                        form.data.metas[index]?.semanal ?? ''
                                    }
                                    onChange={(event) =>
                                        update(
                                            index,
                                            'semanal',
                                            event.target.value,
                                        )
                                    }
                                />
                            </td>
                            <td>
                                <input
                                    aria-label={`Meta mensal de ${goal.nome}`}
                                    min={0}
                                    max={100000}
                                    placeholder="—"
                                    type="number"
                                    value={form.data.metas[index]?.mensal ?? ''}
                                    onChange={(event) =>
                                        update(
                                            index,
                                            'mensal',
                                            event.target.value,
                                        )
                                    }
                                />
                            </td>
                            <td className="mm-goal-campaign">
                                {goal.geral ?? '—'}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
            {firstError && <span className="field-error">{firstError}</span>}
        </RecordModal>
    );
}

function PrizeCard({ challenge }: { challenge: Challenge | null }) {
    const calm = useReducedMotion();
    const clock = useClock(
        challenge?.status === 'ativo' ? challenge.fim : null,
    );
    const time = clock
        ? `${clock.parts[0].v !== '00' ? `${clock.parts[0].v}d ` : ''}${clock.parts[1].v}:${clock.parts[2].v}:${clock.parts[3].v}`
        : '--:--:--';

    return (
        <motion.section
            aria-label="Prêmio da missão"
            className="mm-card mm-card-turbo"
            animate={
                calm
                    ? undefined
                    : {
                          boxShadow: [
                              '0 0 0 0 rgba(242,182,50,.6)',
                              '0 0 0 16px rgba(242,182,50,0)',
                          ],
                      }
            }
            transition={{ duration: 1.6, repeat: Infinity, ease: 'easeOut' }}
        >
            <span className="mm-kicker">
                <Zap size={14} />{' '}
                {challenge?.premio ? 'Prêmio da missão' : 'Vale pontos'}
            </span>
            <h2>
                {challenge?.premio ??
                    (challenge && challenge.tipo !== 'melhor_vendedor'
                        ? `${challenge.pontos} ${challenge.pontos === 1 ? 'ponto' : 'pontos'} ${challenge.modo === 'individual' ? 'por meta batida' : 'no ranking'}`
                        : 'Destaque da rede')}
            </h2>
            <p>
                {challenge
                    ? `${scoringRule(challenge)}. Resultado oficial 24 h depois do fim, após a conferência.`
                    : 'Quando uma missão estiver no ar, o prêmio e o tempo restante aparecem aqui.'}
            </p>
            <strong className="mm-turbo-clock">{time}</strong>
        </motion.section>
    );
}

/** Texto da sequência de dias seguidos com matrícula. */
function streakLabel(member: CrewMember): string {
    if (member.sequencia >= 2) {
        return `${member.sequencia} dias seguidos com matrícula`;
    }

    if (member.sequencia === 1) {
        return '1 dia com matrícula (sequência começando)';
    }

    if (member.ultima_matricula) {
        const [, month, day] = member.ultima_matricula.split('-');

        return `Sem sequência agora · última matrícula em ${day}/${month}`;
    }

    return 'Sem sequência agora';
}

export default function DesafiosIndex({
    auth,
    units,
    selectedUnitId,
    challenges,
    finished,
    ranking,
    month,
    feed,
    crew,
    crewCounts,
    reactions,
    reactionTotals,
    canManage,
    tipos,
    goals,
}: Props) {
    const [creating, setCreating] = useState(false);
    const [editingGoals, setEditingGoals] = useState(false);
    usePoll(60000, {
        only: [
            'challenges',
            'finished',
            'ranking',
            'feed',
            'crew',
            'reactions',
            'reactionTotals',
        ],
    });

    const featured = featuredChallenge(challenges);
    const others = challenges.filter(
        (challenge) => challenge.id !== featured?.id,
    );
    const now = new Date();
    const maxPoints = Math.max(1, ...ranking.map((row) => row.pontos));

    const recentWin = useMemo(() => {
        const candidate = finished[0];
        if (!candidate?.congelado_em) {
            return null;
        }
        const age = Date.now() - new Date(candidate.congelado_em).getTime();

        return age < 3 * 86400000 &&
            candidate.rows.some((row) => row.pontos > 0)
            ? candidate
            : null;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [finished[0]?.id, finished[0]?.congelado_em]);
    const victory = useVictory(recentWin);
    const [celebrating, setCelebrating] = useState<Challenge | null>(null);
    const overlay = celebrating ?? (victory.open ? recentWin : null);

    const ticker: TickerItem[] = [
        ...feed.slice(0, 5).map((item) => ({
            tag: 'AO VIVO',
            text: `${item.unidade} ${item.texto} · ${item.desafio}`,
        })),
        ...challenges
            .filter(
                (challenge) =>
                    challenge.status === 'ativo' &&
                    challenge.modo === 'geral' &&
                    challenge.rows[0]?.progresso > 0,
            )
            .map((challenge) => ({
                tag: 'LIDERANÇA',
                text: `${challenge.rows[0].rotulo.split(' · ')[0]} lidera ${challenge.titulo}`,
            })),
        ...challenges
            .filter((challenge) => challenge.status === 'ativo')
            .flatMap((challenge) =>
                goalHits(challenge).map((row) => ({
                    tag: 'META BATIDA',
                    text: `${row.rotulo} bateu a meta${row.meta ? ` de ${row.meta}` : ''} · ${challenge.titulo}`,
                })),
            ),
        ...(ranking[0]?.pontos > 0
            ? [
                  {
                      tag: 'RANKING',
                      text: `${ranking[0].nome} lidera ${month} com ${ranking[0].pontos} pts`,
                  },
              ]
            : []),
        ...finished.slice(0, 2).flatMap((challenge) => {
            if (challenge.modo === 'individual') {
                const hits = goalHits(challenge);

                return hits.length > 0
                    ? [
                          {
                              tag: 'VITÓRIA',
                              text:
                                  hits.length === 1
                                      ? `${hits[0].rotulo} bateu a meta em ${challenge.titulo}`
                                      : `${hits.length} escolas bateram a meta em ${challenge.titulo}`,
                          },
                      ]
                    : [];
            }
            const winner = challenge.rows.find(
                (row) => row.posicao === 1 && row.pontos > 0,
            );

            return winner
                ? [
                      {
                          tag: 'VITÓRIA',
                          text: `${winner.rotulo.split(' · ')[0]} venceu ${challenge.titulo}`,
                      },
                  ]
                : [];
        }),
        ...challenges
            .filter((challenge) => (reactionTotals[challenge.id] ?? 0) > 0)
            .map((challenge) => ({
                tag: 'TORCIDA',
                text: `${reactionTotals[challenge.id]} reações em ${challenge.titulo}`,
            })),
        ...challenges
            .filter((challenge) => challenge.status === 'agendado')
            .map((challenge) => ({
                tag: 'EM BREVE',
                text: `${challenge.titulo} decola em ${formatDate(challenge.inicio)}`,
            })),
    ];

    return (
        <VisitLayout
            active="desafios"
            auth={auth}
            selectedUnitId={selectedUnitId}
            fullBleed
            title="Desafios"
            units={units}
        >
            <MotionConfig reducedMotion="user">
                <div className="mm-arena">
                    <Ticker
                        items={
                            ticker.length > 0
                                ? ticker
                                : [
                                      {
                                          tag: 'AO VIVO',
                                          text: 'Aguardando a primeira matrícula da missão',
                                      },
                                  ]
                        }
                    />
                    <div className="mm-main">
                        <section className="mm-hero">
                            <div className="mm-hero-copy">
                                <span className="mm-kicker">
                                    Temporada {now.getFullYear()} · Semana{' '}
                                    {isoWeek(now)}
                                </span>
                                <h1>Missão Matrícula</h1>
                                <p>
                                    {featured ? (
                                        <>
                                            Em destaque:{' '}
                                            <strong>{featured.titulo}</strong> ·{' '}
                                            {pointsLabel(featured)}.{' '}
                                            {featured.modo === 'individual'
                                                ? 'Cada escola voa rumo à própria meta.'
                                                : featured.tipo === 'corrida'
                                                  ? 'Primeira unidade a pousar na Lua leva a missão.'
                                                  : 'Cada matrícula é combustível.'}
                                        </>
                                    ) : (
                                        'Cada matrícula é combustível. Primeira unidade a pousar na Lua leva a missão.'
                                    )}
                                </p>
                            </div>
                            <div className="mm-hero-side">
                                <ClockBlocks challenge={featured} />
                                {canManage && (
                                    <div className="mm-hero-actions">
                                        <motion.button
                                            className="mm-btn-gold"
                                            onClick={() => setCreating(true)}
                                            type="button"
                                            whileHover={{ y: -2 }}
                                            whileTap={{ scale: 0.96 }}
                                        >
                                            <Rocket size={18} /> Nova missão
                                        </motion.button>
                                        <button
                                            className="mm-btn-ghost"
                                            onClick={() =>
                                                setEditingGoals(true)
                                            }
                                            type="button"
                                        >
                                            <Target size={16} /> Metas das
                                            escolas
                                        </button>
                                    </div>
                                )}
                            </div>
                        </section>

                        {featured ? (
                            <RaceTrack
                                challenge={featured}
                                crewCounts={crewCounts}
                                heading
                                footer={
                                    <a
                                        className="mm-race-link"
                                        href={`/desafios/${featured.id}`}
                                    >
                                        Ver missão completa{' '}
                                        <ArrowRight size={15} />
                                    </a>
                                }
                            />
                        ) : (
                            <section
                                className="mm-race mm-race-idle"
                                aria-label="Corrida espacial"
                            >
                                <Starfield />
                                <Rocket size={48} color="#75b9ef" />
                                <h2>Nenhuma missão no ar</h2>
                                <p>
                                    {canManage
                                        ? 'Lance a primeira missão e as unidades entram na corrida automaticamente.'
                                        : 'Fique de olho: a próxima missão decola em breve.'}
                                </p>
                                {canManage && (
                                    <button
                                        className="mm-btn-gold"
                                        onClick={() => setCreating(true)}
                                        type="button"
                                    >
                                        <Rocket size={18} /> Nova missão
                                    </button>
                                )}
                            </section>
                        )}

                        <div className="mm-cards">
                            <section
                                aria-label="Ranking do mês"
                                className="mm-card"
                            >
                                <span className="mm-kicker">
                                    <Trophy size={14} /> Ranking de {month}
                                </span>
                                <h2>
                                    {ranking[0]?.pontos > 0
                                        ? `${ranking[0].nome} na frente`
                                        : 'Pódio do mês'}
                                </h2>
                                {ranking.length === 0 ? (
                                    <p>Sem unidades ativas.</p>
                                ) : (
                                    <ol className="mm-ranking">
                                        {ranking.slice(0, 4).map((row) => (
                                            <li key={row.unidade_id}>
                                                <span className="mm-ranking-name">
                                                    <Emoji
                                                        name={
                                                            medalEmojis[
                                                                Math.min(
                                                                    row.posicao,
                                                                    4,
                                                                ) - 1
                                                            ]
                                                        }
                                                        size={22}
                                                    />
                                                    {row.posicao}º {row.nome}
                                                </span>
                                                <strong>
                                                    {row.pontos} pts
                                                </strong>
                                                <GoldBar
                                                    pct={
                                                        (row.pontos /
                                                            maxPoints) *
                                                        100
                                                    }
                                                    height={6}
                                                />
                                            </li>
                                        ))}
                                    </ol>
                                )}
                                <span className="mm-card-foot">
                                    Só entram resultados oficiais (24 h após o
                                    fim).
                                </span>
                            </section>

                            <PrizeCard challenge={featured} />

                            <section
                                aria-label="Torcida"
                                className="mm-card"
                                id="torcida"
                            >
                                <span className="mm-kicker">
                                    <Sparkles size={14} /> Torcida
                                </span>
                                <h2>Reações ao vivo</h2>
                                <p>
                                    {featured
                                        ? `Mande energia para a missão ${featured.titulo}. Cada reação sobe como bolha.`
                                        : 'Quando houver missão no ar, a torcida aparece aqui.'}
                                </p>
                                {featured && reactions[featured.id] && (
                                    <ReactionBar
                                        challengeId={featured.id}
                                        reactions={reactions[featured.id]}
                                    />
                                )}
                            </section>
                        </div>

                        <section
                            aria-label="Melhores tripulantes"
                            className="mm-crew"
                        >
                            <div className="mm-section-head">
                                <h2>Tripulantes da semana</h2>
                                <span>
                                    Posição: quem mais matriculou de segunda até
                                    agora
                                </span>
                            </div>
                            {crew.length === 0 ? (
                                <p className="mm-empty">
                                    Ninguém matriculou nesta semana ainda. A
                                    vaga no pódio está aberta!
                                </p>
                            ) : (
                                <ol className="mm-crew-list">
                                    {crew.map((member, index) => (
                                        <motion.li
                                            key={member.vendedor_id}
                                            initial={{ y: 12, opacity: 0 }}
                                            animate={{ y: 0, opacity: 1 }}
                                            transition={{ delay: index * 0.08 }}
                                        >
                                            <div className="mm-crew-head">
                                                <span
                                                    className="mm-crew-badge"
                                                    style={{
                                                        background:
                                                            medalColors[
                                                                member.posicao -
                                                                    1
                                                            ] ??
                                                            medalColors[index],
                                                    }}
                                                    title={
                                                        member.empate
                                                            ? 'Empatado: mesmo número de matrículas na semana'
                                                            : undefined
                                                    }
                                                >
                                                    {member.posicao}º
                                                </span>
                                                <span className="mm-crew-name">
                                                    <strong>
                                                        {member.nome}
                                                    </strong>
                                                    <span>
                                                        {member.unidade}
                                                    </span>
                                                    {member.empate && (
                                                        <span className="mm-crew-tie">
                                                            Empatado
                                                        </span>
                                                    )}
                                                </span>
                                            </div>
                                            {member.matriculas !== null && (
                                                <span className="mm-crew-total">
                                                    {member.matriculas}{' '}
                                                    {member.matriculas === 1
                                                        ? 'matrícula'
                                                        : 'matrículas'}{' '}
                                                    na semana
                                                </span>
                                            )}
                                            {member.percentual >= 80 ? (
                                                <GoldBar
                                                    pct={member.percentual}
                                                    height={8}
                                                />
                                            ) : (
                                                <span className="mm-crew-bar">
                                                    <motion.span
                                                        initial={{ width: 0 }}
                                                        animate={{
                                                            width: `${member.percentual}%`,
                                                        }}
                                                        transition={{
                                                            type: 'spring',
                                                            stiffness: 80,
                                                            damping: 16,
                                                        }}
                                                    />
                                                </span>
                                            )}
                                            <span className="mm-crew-streak">
                                                {member.sequencia >= 2 && (
                                                    <motion.span
                                                        className="mm-flick"
                                                        animate={{
                                                            scale: [1, 1.18, 1],
                                                            rotate: [-4, 4, -4],
                                                        }}
                                                        transition={{
                                                            duration: 1,
                                                            repeat: Infinity,
                                                            ease: 'easeInOut',
                                                        }}
                                                    >
                                                        <Emoji
                                                            name="fire"
                                                            size={18}
                                                        />
                                                    </motion.span>
                                                )}
                                                {streakLabel(member)}
                                            </span>
                                        </motion.li>
                                    ))}
                                </ol>
                            )}
                            {crew.length > 0 && (
                                <dl className="mm-crew-legend">
                                    <div>
                                        <dt>Posição</dt>
                                        <dd>
                                            Número de matrículas de segunda até
                                            agora. Quem tem o mesmo número
                                            divide a posição.
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            <Emoji name="fire" size={14} /> Dias
                                            seguidos com matrícula
                                        </dt>
                                        <dd>
                                            Dias em sequência, até hoje, em que
                                            a pessoa fez pelo menos uma
                                            matrícula (domingo não conta). Um
                                            dia sem matrícula zera. É um bônus
                                            de constância e não muda a posição.
                                        </dd>
                                    </div>
                                </dl>
                            )}
                        </section>

                        <div className="mm-bottom">
                            <section
                                className="mm-panel"
                                aria-label="Outras missões"
                            >
                                <div className="mm-section-head">
                                    <h2>Outras missões</h2>
                                    <span>{others.length} no radar</span>
                                </div>
                                {others.length === 0 ? (
                                    <p className="mm-empty">
                                        Só a missão em destaque está no ar
                                        agora.
                                    </p>
                                ) : (
                                    <div className="mm-mission-list">
                                        {others.map((challenge) => (
                                            <motion.a
                                                className="mm-mission"
                                                href={`/desafios/${challenge.id}`}
                                                key={challenge.id}
                                                whileHover={{ y: -3 }}
                                            >
                                                <div className="mm-mission-head">
                                                    <strong>
                                                        {challenge.titulo}
                                                    </strong>
                                                    <span className="mm-mission-tags">
                                                        <ModeChip
                                                            modo={
                                                                challenge.modo
                                                            }
                                                        />
                                                        <StatusChip
                                                            status={
                                                                challenge.status
                                                            }
                                                        />
                                                    </span>
                                                </div>
                                                <span className="mm-mission-meta">
                                                    {formatDate(
                                                        challenge.inicio,
                                                    )}{' '}
                                                    a{' '}
                                                    {formatDate(challenge.fim)}{' '}
                                                    · {pointsLabel(challenge)}
                                                    {challenge.premio && (
                                                        <>
                                                            {' '}
                                                            · <Gift
                                                                size={13}
                                                            />{' '}
                                                            {challenge.premio}
                                                        </>
                                                    )}
                                                </span>
                                                {challenge.rows
                                                    .slice(0, 3)
                                                    .map((row) => (
                                                        <span
                                                            className="mm-mini-lane"
                                                            key={row.key}
                                                        >
                                                            <span>
                                                                {row.posicao}º{' '}
                                                                {
                                                                    row.rotulo.split(
                                                                        ' · ',
                                                                    )[0]
                                                                }
                                                            </span>
                                                            <span className="mm-mini-bar">
                                                                <motion.span
                                                                    initial={{
                                                                        width: 0,
                                                                    }}
                                                                    animate={{
                                                                        width: `${row.progresso}%`,
                                                                    }}
                                                                    transition={{
                                                                        type: 'spring',
                                                                        stiffness: 80,
                                                                        damping: 16,
                                                                    }}
                                                                />
                                                            </span>
                                                            <strong>
                                                                {row.valor ===
                                                                null
                                                                    ? `${row.progresso}%`
                                                                    : row.meta
                                                                      ? `${row.valor}/${row.meta}`
                                                                      : row.valor}
                                                            </strong>
                                                        </span>
                                                    ))}
                                            </motion.a>
                                        ))}
                                    </div>
                                )}
                            </section>

                            <aside className="mm-side">
                                {/* Lance a lance permitiria contar o realizado (D-048). */}
                                {canManage && (
                                    <section
                                        className="mm-panel"
                                        aria-label="Ao vivo"
                                    >
                                        <h2>
                                            <span className="mm-live-dot" /> Ao
                                            vivo
                                        </h2>
                                        {feed.length === 0 ? (
                                            <p className="mm-empty">
                                                Os lances aparecem aqui assim
                                                que acontecem.
                                            </p>
                                        ) : (
                                            <ul className="mm-feed">
                                                <AnimatePresence
                                                    initial={false}
                                                >
                                                    {feed.map((item) => (
                                                        <motion.li
                                                            key={item.key}
                                                            layout
                                                            initial={{
                                                                x: -16,
                                                                opacity: 0,
                                                            }}
                                                            animate={{
                                                                x: 0,
                                                                opacity: 1,
                                                            }}
                                                        >
                                                            <Emoji
                                                                name="bolt"
                                                                size={18}
                                                            />
                                                            <div>
                                                                <strong>
                                                                    {
                                                                        item.unidade
                                                                    }
                                                                </strong>{' '}
                                                                {item.texto}
                                                                <small>
                                                                    {
                                                                        item.desafio
                                                                    }{' '}
                                                                    ·{' '}
                                                                    {relativeTime(
                                                                        item.em,
                                                                    )}
                                                                </small>
                                                            </div>
                                                        </motion.li>
                                                    ))}
                                                </AnimatePresence>
                                            </ul>
                                        )}
                                    </section>
                                )}

                                <section
                                    className="mm-panel"
                                    aria-label="Encerrados"
                                >
                                    <h2>
                                        <Flag size={18} /> Encerrados
                                    </h2>
                                    {finished.length === 0 ? (
                                        <p className="mm-empty">
                                            Os vencedores oficiais aparecem
                                            aqui.
                                        </p>
                                    ) : (
                                        <ul className="mm-finished">
                                            {finished.map((challenge) => {
                                                const winner =
                                                    challenge.rows.find(
                                                        (row) =>
                                                            row.posicao === 1 &&
                                                            row.pontos > 0,
                                                    );
                                                const hits =
                                                    goalHits(challenge);
                                                const result =
                                                    challenge.modo ===
                                                    'individual'
                                                        ? hits.length > 0
                                                            ? `${hits.length} ${hits.length === 1 ? 'escola bateu' : 'escolas bateram'} a meta`
                                                            : 'Ninguém bateu a meta'
                                                        : winner
                                                          ? winner.rotulo.split(
                                                                ' · ',
                                                            )[0]
                                                          : 'Sem vencedor';

                                                return (
                                                    <li key={challenge.id}>
                                                        <a
                                                            href={`/desafios/${challenge.id}`}
                                                        >
                                                            <span>
                                                                {
                                                                    challenge.titulo
                                                                }
                                                            </span>
                                                            <small>
                                                                <Emoji
                                                                    name="trophy"
                                                                    size={16}
                                                                />{' '}
                                                                {result}
                                                            </small>
                                                        </a>
                                                        {winner && (
                                                            <button
                                                                aria-label={`Ver comemoração de ${challenge.titulo}`}
                                                                className="mm-replay"
                                                                onClick={() =>
                                                                    setCelebrating(
                                                                        challenge,
                                                                    )
                                                                }
                                                                type="button"
                                                            >
                                                                <Sparkles
                                                                    size={16}
                                                                />
                                                            </button>
                                                        )}
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                </section>
                            </aside>
                        </div>
                    </div>
                </div>
                <AnimatePresence>
                    {overlay && (
                        <VictoryOverlay
                            challenge={overlay}
                            key={overlay.id}
                            onClose={() => {
                                setCelebrating(null);
                                victory.close();
                            }}
                        />
                    )}
                </AnimatePresence>
                {creating && (
                    <NewChallengeModal
                        goals={goals}
                        onClose={() => setCreating(false)}
                        onEditGoals={() => {
                            setCreating(false);
                            setEditingGoals(true);
                        }}
                        tipos={tipos}
                    />
                )}
                {editingGoals && (
                    <GoalsModal
                        goals={goals}
                        onClose={() => setEditingGoals(false)}
                    />
                )}
            </MotionConfig>
        </VisitLayout>
    );
}

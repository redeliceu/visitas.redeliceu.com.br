import { router } from '@inertiajs/react';
import confetti from 'canvas-confetti';
import { RotateCcw, X } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import type { ReactNode } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { Challenge, ChallengeRow, Reaction } from './shared';
import {
    clockCaption,
    Emoji,
    clockTarget,
    formatDate,
    formatDateTime,
    goalHits,
    laneColors,
    reactionStyles,
    singular,
    StatusChip,
    useClock,
} from './shared';

/* ---------- Céu estrelado (sempre, devagar) ---------- */

function seeded(seed: number) {
    let value = seed;

    return () => {
        value = (value * 9301 + 49297) % 233280;

        return value / 233280;
    };
}

export function Starfield({
    count = 40,
    seed = 7,
}: {
    count?: number;
    seed?: number;
}) {
    const calm = useReducedMotion();
    const stars = useMemo(() => {
        const rnd = seeded(seed);

        return Array.from({ length: count }, (_, index) => ({
            key: index,
            size: 1 + Math.round(rnd() * 2),
            left: `${(rnd() * 100).toFixed(1)}%`,
            top: `${(rnd() * 100).toFixed(1)}%`,
            delay: rnd() * 3,
        }));
    }, [count, seed]);

    return (
        <>
            {stars.map((star) => (
                <motion.span
                    aria-hidden="true"
                    className="mm-star"
                    key={star.key}
                    style={{
                        left: star.left,
                        top: star.top,
                        width: star.size,
                        height: star.size,
                    }}
                    initial={{ opacity: 0.25 }}
                    animate={
                        calm ? { opacity: 0.6 } : { opacity: [0.25, 1, 0.25] }
                    }
                    transition={
                        calm
                            ? undefined
                            : {
                                  duration: 3,
                                  repeat: Infinity,
                                  ease: 'easeInOut',
                                  delay: star.delay,
                              }
                    }
                />
            ))}
        </>
    );
}

/* ---------- Faixa "ao vivo" ---------- */

export type TickerItem = { tag: string; text: string };

export function Ticker({ items }: { items: TickerItem[] }) {
    const calm = useReducedMotion();
    if (items.length === 0) {
        return null;
    }
    const loop = [...items, ...items];

    return (
        <div className="mm-ticker" aria-label="Transmissão ao vivo">
            <motion.div
                className="mm-ticker-track"
                animate={calm ? undefined : { x: ['0%', '-50%'] }}
                transition={{
                    duration: Math.max(18, items.length * 6),
                    repeat: Infinity,
                    ease: 'linear',
                }}
            >
                {loop.map((item, index) => (
                    <span key={`${item.tag}-${index}`}>
                        <strong>{item.tag}</strong> {item.text}
                    </span>
                ))}
            </motion.div>
        </div>
    );
}

/* ---------- Relógio em blocos ---------- */

export function ClockBlocks({ challenge }: { challenge: Challenge | null }) {
    const clock = useClock(clockTarget(challenge));
    const calm = useReducedMotion();
    const finalMinute =
        challenge?.status === 'ativo' && clock !== null && clock.seconds <= 60;

    if (!challenge || !clock) {
        return null;
    }

    return (
        <div className="mm-clock-wrap">
            <span className="mm-clock-caption">{clockCaption(challenge)}</span>
            <div className="mm-clock" aria-label={clockCaption(challenge)}>
                {clock.parts.map((part) => (
                    <div className="mm-clock-box" key={part.l}>
                        <motion.strong
                            key={finalMinute ? part.v : part.l}
                            animate={
                                finalMinute && !calm
                                    ? {
                                          scale: [1, 1.25, 1],
                                          color: [
                                              '#f2b632',
                                              '#ffffff',
                                              '#f2b632',
                                          ],
                                      }
                                    : undefined
                            }
                            transition={{ duration: 1 }}
                        >
                            {part.v}
                        </motion.strong>
                        <span>{part.l}</span>
                    </div>
                ))}
            </div>
        </div>
    );
}

/* ---------- Barra dourada com brilho ---------- */

export function GoldBar({
    pct,
    height = 16,
}: {
    pct: number;
    height?: number;
}) {
    const calm = useReducedMotion();

    return (
        <div className="mm-goldbar" style={{ height }}>
            <motion.span
                className="mm-gold-shine"
                style={{ height }}
                initial={{ width: 0 }}
                animate={{
                    width: `${Math.min(100, Math.max(0, pct))}%`,
                    ...(calm
                        ? {}
                        : { backgroundPosition: ['-200% 0%', '200% 0%'] }),
                }}
                transition={{
                    width: { type: 'spring', stiffness: 90, damping: 16 },
                    backgroundPosition: {
                        duration: 3,
                        repeat: Infinity,
                        ease: 'linear',
                    },
                }}
            />
        </div>
    );
}

/* ---------- Foguete ---------- */

function RocketSvg({
    body,
    wing,
    initial,
    label,
}: {
    body: string;
    wing: string;
    initial: string;
    label: string;
}) {
    return (
        <svg
            role="img"
            aria-label={label}
            width="66"
            height="40"
            viewBox="0 0 66 40"
        >
            <path
                d="M6 20 Q20 4 44 8 Q62 12 64 20 Q62 28 44 32 Q20 36 6 20Z"
                fill={body}
            />
            <circle
                cx="44"
                cy="20"
                r="6"
                fill="#0e2438"
                stroke="#ffffff"
                strokeWidth="2"
            />
            <path d="M14 10 L4 2 L10 16Z M14 30 L4 38 L10 24Z" fill={wing} />
            <text
                x="22"
                y="24"
                fontSize="11"
                fontWeight="800"
                fill="#0e2438"
                fontFamily="Inter, sans-serif"
            >
                {initial}
            </text>
        </svg>
    );
}

function initials(name: string): string {
    const clean = name
        .replace(/^(unidade|colégio|colegio|liceu)\s+/i, '')
        .trim();
    const words = clean.split(/\s+/).filter(Boolean);
    if (words.length === 0) {
        return '?';
    }

    return words.length === 1
        ? words[0].slice(0, 2).toUpperCase()
        : (words[0][0] + words[1][0]).toUpperCase();
}

type Boost = { key: string; text: string; id: number };

/** Avisos de avanço: compara o placar novo com o anterior a cada atualização. */
function useBoosts(rows: ChallengeRow[], unidade: string) {
    const previous = useRef<Map<
        string,
        { valor: number | null; progresso: number; posicao: number }
    > | null>(null);
    const [boosts, setBoosts] = useState<Boost[]>([]);

    useEffect(() => {
        const before = previous.current;
        previous.current = new Map(
            rows.map((row) => [
                row.key,
                {
                    valor: row.valor,
                    progresso: row.progresso,
                    posicao: row.posicao,
                },
            ]),
        );
        if (!before) {
            return;
        }
        const fresh: Boost[] = [];
        rows.forEach((row) => {
            const old = before.get(row.key);
            if (!old) {
                return;
            }
            const gained = (row.valor ?? 0) - (old.valor ?? 0);
            if (gained > 0 || row.progresso > old.progresso) {
                const passed = row.posicao < old.posicao;
                const advance =
                    row.valor === null
                        ? `avançou para ${row.progresso}%`
                        : `+${gained} ${gained === 1 ? singular(unidade) : unidade}`;
                fresh.push({
                    key: row.key,
                    id: Date.now() + row.progresso,
                    text: `${advance}${passed ? ' · ultrapassagem!' : ''}`,
                });
            }
        });
        if (fresh.length === 0) {
            return;
        }
        setBoosts((current) => [
            ...current.filter((b) => !fresh.some((f) => f.key === b.key)),
            ...fresh,
        ]);
        const timer = window.setTimeout(
            () =>
                setBoosts((current) =>
                    current.filter((b) => !fresh.includes(b)),
                ),
            2700,
        );

        return () => window.clearTimeout(timer);
    }, [rows, unidade]);

    return boosts;
}

export function RaceTrack({
    challenge,
    crewCounts = {},
    footer,
    limit,
    heading = false,
}: {
    challenge: Challenge;
    crewCounts?: Record<string, number>;
    footer?: ReactNode;
    limit?: number;
    /** Mostra título, formato, status e período da missão no topo da pista. */
    heading?: boolean;
}) {
    const calm = useReducedMotion();
    const rows = limit ? challenge.rows.slice(0, limit) : challenge.rows;
    const boosts = useBoosts(challenge.rows, challenge.unidade);
    const isRace = challenge.tipo === 'corrida';
    const individual = challenge.modo === 'individual';
    const bySeller = challenge.por_vendedor;
    const colorIndex = useMemo(() => {
        const sorted = [...challenge.rows].map((row) => row.key).sort();

        return new Map(sorted.map((key, index) => [key, index]));
    }, [challenge.rows]);

    // Linhas sem número chegam só com o percentual (D-048, D-049).
    const hidden = challenge.rows.some((row) => row.valor === null);
    const total = challenge.rows.reduce(
        (sum, row) => sum + (row.valor ?? 0),
        0,
    );
    const leader = challenge.rows[0];
    const leaderName = leader?.rotulo.split(' · ')[0];
    const metaTotal = challenge.rows.reduce(
        (sum, row) => sum + (row.meta ?? 0),
        0,
    );
    const hits = challenge.rows.filter((row) => row.chegou).length;
    // Só o essencial: dois números e uma linha de contexto.
    const leading = Boolean(leader && leader.progresso > 0);
    const allStats: Array<{ label: string; value: string; gold?: boolean }> =
        individual
            ? [
                  {
                      label: 'metas batidas',
                      value: `${hits}/${challenge.rows.length}`,
                      gold: hits > 0,
                  },
                  {
                      label: `${challenge.unidade} de ${metaTotal}`,
                      value: String(total),
                  },
              ]
            : [
                  {
                      label: 'na frente',
                      value: leading ? (leaderName ?? '—') : '—',
                      gold: leading,
                  },
                  {
                      label: `${challenge.unidade} somadas`,
                      value: String(total),
                  },
              ];
    // O segundo número é sempre uma soma de registros.
    const stats = hidden ? allStats.slice(0, 1) : allStats;
    const rule = individual
        ? 'Cada escola contra a própria meta'
        : isRace
          ? challenge.alvo === null
              ? 'Vence quem completar a corrida primeiro'
              : `Primeira a chegar a ${challenge.alvo} ${challenge.alvo === 1 ? 'matrícula' : 'matrículas'}`
          : `Vence quem tiver mais ${challenge.unidade}`;

    return (
        <section aria-label="Corrida espacial" className="mm-race">
            <Starfield />
            <div className="mm-race-top">
                <div className="mm-race-title">
                    {heading && <h2>{challenge.titulo}</h2>}
                    <p className="mm-race-sub">
                        {heading && <StatusChip status={challenge.status} />}
                        <span>
                            {rule}
                            {heading &&
                                ` · ${formatDate(challenge.inicio)} a ${formatDate(challenge.fim)}`}
                        </span>
                    </p>
                </div>
                <dl className="mm-race-stats">
                    {stats.map((stat) => (
                        <div
                            className={stat.gold ? 'is-gold' : undefined}
                            key={stat.label}
                        >
                            <dd>{stat.value}</dd>
                            <dt>{stat.label}</dt>
                        </div>
                    ))}
                </dl>
            </div>

            {rows.length === 0 ? (
                <p className="mm-race-empty">
                    {challenge.status === 'agendado'
                        ? 'Os foguetes estão na plataforma. A contagem já começou!'
                        : `Ninguém pontuou ainda. A primeira ${singular(challenge.unidade)} acende o motor!`}
                </p>
            ) : (
                <ol className="mm-lanes">
                    {rows.map((row) => {
                        const colors =
                            laneColors[
                                (colorIndex.get(row.key) ?? 0) %
                                    laneColors.length
                            ];
                        const [name, sub] = bySeller
                            ? row.rotulo.split(' · ')
                            : [row.rotulo, null];
                        const crew = row.unidade_id
                            ? crewCounts[row.unidade_id]
                            : undefined;
                        const boost = boosts.find((b) => b.key === row.key);
                        const pct = Math.min(100, Math.max(0, row.progresso));

                        return (
                            <motion.li
                                className="mm-lane"
                                key={row.key}
                                layout={!calm}
                                transition={{
                                    type: 'spring',
                                    stiffness: 220,
                                    damping: 26,
                                }}
                            >
                                <span className="mm-lane-name">
                                    <strong title={name}>
                                        {row.posicao}º {name}
                                    </strong>
                                    <span>
                                        {bySeller
                                            ? sub
                                            : individual && row.chegou
                                              ? `meta batida · +${challenge.pontos} pts`
                                              : individual && row.meta !== null
                                                ? `faltam ${row.meta - (row.valor ?? 0)}`
                                                : crew
                                                  ? `${crew} ${crew === 1 ? 'tripulante' : 'tripulantes'}`
                                                  : row.pontos > 0
                                                    ? `+${row.pontos} pts`
                                                    : ' '}
                                    </span>
                                    {row.destaque && (
                                        <span
                                            style={{
                                                fontSize: 11,
                                                opacity: 0.85,
                                            }}
                                            title="Vendedor destaque da escola"
                                        >
                                            ⭐ {row.destaque.nome}
                                            {row.destaque.taxa !== null &&
                                                ` · ${row.destaque.taxa}%`}
                                        </span>
                                    )}
                                </span>
                                <span className="mm-rail">
                                    <span className="mm-rail-inner">
                                        {[25, 50, 75].map((mark) => (
                                            <span
                                                aria-hidden="true"
                                                className={`mm-orbit${pct >= mark ? ' is-passed' : ''}`}
                                                key={mark}
                                                style={{ left: `${mark}%` }}
                                            />
                                        ))}
                                        <span
                                            aria-hidden="true"
                                            className="mm-finish"
                                        />
                                        <motion.span
                                            aria-hidden="true"
                                            className="mm-trail"
                                            style={{
                                                background: `${colors.body}66`,
                                            }}
                                            initial={{ width: 0 }}
                                            animate={{
                                                width: `calc(${pct}% + 46px)`,
                                            }}
                                            transition={{
                                                type: 'spring',
                                                stiffness: 70,
                                                damping: 14,
                                            }}
                                        />
                                        <motion.span
                                            className="mm-rocket"
                                            initial={{ left: '0%' }}
                                            animate={{ left: `${pct}%` }}
                                            transition={{
                                                type: 'spring',
                                                stiffness: 70,
                                                damping: 11,
                                            }}
                                        >
                                            <motion.span
                                                className="mm-rocket-body"
                                                animate={
                                                    calm
                                                        ? undefined
                                                        : {
                                                              y: [0, -4, 0],
                                                              rotate: [
                                                                  0, -2, 0,
                                                              ],
                                                          }
                                                }
                                                transition={{
                                                    duration: 2.2,
                                                    repeat: Infinity,
                                                    ease: 'easeInOut',
                                                }}
                                            >
                                                <motion.span
                                                    aria-hidden="true"
                                                    className="mm-flame"
                                                    animate={
                                                        calm
                                                            ? undefined
                                                            : boost
                                                              ? {
                                                                    scaleX: [
                                                                        1.7, 1,
                                                                        1.7,
                                                                    ],
                                                                    opacity: [
                                                                        1, 0.8,
                                                                        1,
                                                                    ],
                                                                }
                                                              : {
                                                                    scaleX: [
                                                                        1, 0.6,
                                                                        1,
                                                                    ],
                                                                    opacity: [
                                                                        0.95,
                                                                        0.6,
                                                                        0.95,
                                                                    ],
                                                                }
                                                    }
                                                    transition={{
                                                        duration: 0.18,
                                                        repeat: Infinity,
                                                        ease: 'easeInOut',
                                                    }}
                                                />
                                                <RocketSvg
                                                    body={
                                                        row.chegou
                                                            ? '#f2b632'
                                                            : colors.body
                                                    }
                                                    wing={colors.wing}
                                                    initial={initials(name)}
                                                    label={`Foguete de ${name}`}
                                                />
                                            </motion.span>
                                        </motion.span>
                                    </span>
                                    <AnimatePresence>
                                        {boost && (
                                            <motion.span
                                                className="mm-toast"
                                                key={boost.id}
                                                initial={{
                                                    y: 12,
                                                    scale: 0.8,
                                                    opacity: 0,
                                                }}
                                                animate={{
                                                    y: 0,
                                                    scale: 1,
                                                    opacity: 1,
                                                }}
                                                exit={{ y: -18, opacity: 0 }}
                                                transition={{
                                                    type: 'spring',
                                                    stiffness: 300,
                                                    damping: 18,
                                                }}
                                            >
                                                {boost.text}
                                            </motion.span>
                                        )}
                                    </AnimatePresence>
                                </span>
                                <span className="mm-lane-score">
                                    <strong>
                                        {isRace ||
                                        individual ||
                                        row.valor === null
                                            ? `${Math.round(pct)}%`
                                            : row.valor}
                                    </strong>
                                    <span>
                                        {row.valor === null
                                            ? individual
                                                ? 'da meta'
                                                : isRace
                                                  ? 'da corrida'
                                                  : 'do líder'
                                            : individual ||
                                                (isRace &&
                                                    challenge.alvo !== null)
                                              ? `${row.valor} de ${individual ? row.meta : challenge.alvo}`
                                              : challenge.conversao &&
                                                  row.base != null
                                                ? `de ${row.base} · ${row.taxa ?? 0}%`
                                                : row.valor === 1
                                                  ? singular(challenge.unidade)
                                                  : challenge.unidade}
                                    </span>
                                </span>
                            </motion.li>
                        );
                    })}
                </ol>
            )}

            {footer && <div className="mm-race-foot">{footer}</div>}
        </section>
    );
}

/* ---------- Torcida (reações) ---------- */

type BurstPart = {
    x: number;
    y: number;
    rotate: number;
    scale: number;
    delay: number;
};
type Burst = { id: number; tipo: string; parts: BurstPart[] };

function burstParts(): BurstPart[] {
    return Array.from({ length: 7 }, (_, index) => ({
        x: (Math.random() - 0.5) * 100,
        y: -(90 + Math.random() * 90),
        rotate: (Math.random() - 0.5) * 80,
        scale: 0.6 + Math.random() * 0.6,
        delay: index * 0.05,
    }));
}

export function ReactionBar({
    challengeId,
    reactions,
}: {
    challengeId: number;
    reactions: Reaction[];
}) {
    const calm = useReducedMotion();
    const [items, setItems] = useState(reactions);
    const [bursts, setBursts] = useState<Burst[]>([]);
    const [pops, setPops] = useState<Record<string, number>>({});

    useEffect(() => setItems(reactions), [reactions]);

    function react(tipo: string) {
        const adding = !items.find((item) => item.tipo === tipo)?.minha;
        setItems((list) =>
            list.map((item) =>
                item.tipo === tipo
                    ? {
                          ...item,
                          minha: adding,
                          total: Math.max(0, item.total + (adding ? 1 : -1)),
                      }
                    : item,
            ),
        );
        setPops((current) => ({
            ...current,
            [tipo]: (current[tipo] ?? 0) + 1,
        }));
        if (adding && !calm) {
            const id = Date.now();
            setBursts((current) => [
                ...current,
                { id, tipo, parts: burstParts() },
            ]);
            window.setTimeout(
                () =>
                    setBursts((current) =>
                        current.filter((burst) => burst.id !== id),
                    ),
                1700,
            );
        }
        router.post(
            `/desafios/${challengeId}/reacoes`,
            { tipo },
            { preserveScroll: true, preserveState: true },
        );
    }

    return (
        <div className="mm-reactions" role="group" aria-label="Reações">
            {items.map((reaction) => {
                const style =
                    reactionStyles[reaction.tipo] ?? reactionStyles.estrela;
                const popped = pops[reaction.tipo] ?? 0;

                return (
                    <motion.button
                        aria-label={`${style.label}: ${reaction.total} ${reaction.total === 1 ? 'reação' : 'reações'}`}
                        aria-pressed={reaction.minha}
                        className={`mm-reaction${reaction.minha ? ' mine' : ''}`}
                        key={reaction.tipo}
                        onClick={() => react(reaction.tipo)}
                        style={{ ['--mm-c' as string]: style.color }}
                        title={style.label}
                        type="button"
                        whileHover={calm ? undefined : { y: -3 }}
                        whileTap={{ scale: 0.92 }}
                    >
                        <motion.span
                            className="mm-reaction-emoji"
                            key={popped}
                            animate={
                                popped > 0 && !calm
                                    ? {
                                          scale: [1, 1.45, 0.9, 1.08, 1],
                                          rotate: [0, -14, 10, -4, 0],
                                      }
                                    : undefined
                            }
                            transition={{ duration: 0.6, ease: 'easeOut' }}
                        >
                            <Emoji name={style.emoji} size={20} />
                        </motion.span>
                        <span className="mm-reaction-count">
                            <AnimatePresence initial={false} mode="popLayout">
                                <motion.span
                                    key={reaction.total}
                                    initial={{ y: 14, opacity: 0 }}
                                    animate={{ y: 0, opacity: 1 }}
                                    exit={{ y: -14, opacity: 0 }}
                                    transition={{
                                        type: 'spring',
                                        stiffness: 400,
                                        damping: 26,
                                    }}
                                >
                                    {reaction.total}
                                </motion.span>
                            </AnimatePresence>
                        </span>
                        <AnimatePresence>
                            {bursts
                                .filter((burst) => burst.tipo === reaction.tipo)
                                .map((burst) => (
                                    <span
                                        aria-hidden="true"
                                        className="mm-burst"
                                        key={burst.id}
                                    >
                                        <motion.span
                                            className="mm-ripple"
                                            initial={{
                                                scale: 0.6,
                                                opacity: 0.55,
                                            }}
                                            animate={{ scale: 2.2, opacity: 0 }}
                                            transition={{
                                                duration: 0.7,
                                                ease: 'easeOut',
                                            }}
                                        />
                                        {burst.parts.map((part, index) => (
                                            <motion.span
                                                className="mm-burst-emoji"
                                                key={index}
                                                initial={{
                                                    x: 0,
                                                    y: 0,
                                                    scale: 0.4,
                                                    opacity: 0,
                                                    rotate: 0,
                                                }}
                                                animate={{
                                                    x: part.x,
                                                    y: part.y,
                                                    scale: part.scale,
                                                    rotate: part.rotate,
                                                    opacity: [0, 1, 1, 0],
                                                }}
                                                transition={{
                                                    duration: 1.3,
                                                    delay: part.delay,
                                                    ease: [0.2, 0.8, 0.3, 1],
                                                    opacity: {
                                                        duration: 1.3,
                                                        delay: part.delay,
                                                        times: [
                                                            0, 0.15, 0.7, 1,
                                                        ],
                                                    },
                                                }}
                                            >
                                                <Emoji
                                                    name={style.emoji}
                                                    size={16}
                                                />
                                            </motion.span>
                                        ))}
                                    </span>
                                ))}
                        </AnimatePresence>
                    </motion.button>
                );
            })}
        </div>
    );
}

/* ---------- Momento da vitória ---------- */

function launchConfetti() {
    const colors = [
        '#f2b632',
        '#75b9ef',
        '#c9dcff',
        '#e0792c',
        '#8fd3c1',
        '#ffffff',
    ];
    const end = Date.now() + 3000;
    const frame = () => {
        void confetti({
            particleCount: 4,
            angle: 60,
            spread: 70,
            origin: { x: 0, y: 0.7 },
            colors,
            zIndex: 2000,
            disableForReducedMotion: true,
        });
        void confetti({
            particleCount: 4,
            angle: 120,
            spread: 70,
            origin: { x: 1, y: 0.7 },
            colors,
            zIndex: 2000,
            disableForReducedMotion: true,
        });
        if (Date.now() < end) {
            window.requestAnimationFrame(frame);
        }
    };
    void confetti({
        particleCount: 140,
        spread: 110,
        origin: { y: 0.35 },
        colors,
        zIndex: 2000,
        disableForReducedMotion: true,
    });
    frame();
}

const slide = (delay: number) => ({
    initial: { y: 30, opacity: 0 },
    animate: { y: 0, opacity: 1 },
    transition: { duration: 0.7, ease: 'easeOut' as const, delay },
});

export function VictoryOverlay({
    challenge,
    onClose,
}: {
    challenge: Challenge;
    onClose: () => void;
}) {
    const calm = useReducedMotion();
    const [round, setRound] = useState(0);
    const winner =
        challenge.rows.find((row) => row.posicao === 1 && row.pontos > 0) ??
        challenge.rows[0];
    const others = challenge.rows
        .filter((row) => row !== winner && row.pontos > 0)
        .slice(0, 2);
    const bySeller = challenge.por_vendedor;
    const name = bySeller ? winner?.rotulo.split(' · ')[0] : winner?.rotulo;
    const hits = goalHits(challenge);

    useEffect(() => {
        launchConfetti();
    }, [round]);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) =>
            event.key === 'Escape' && onClose();
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    if (!winner) {
        return null;
    }

    return (
        <motion.div
            className="mm-victory"
            role="dialog"
            aria-modal="true"
            aria-label="Momento da vitória"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
        >
            <Starfield count={60} seed={11} />
            <button
                className="mm-victory-close"
                onClick={onClose}
                type="button"
                aria-label="Fechar"
            >
                <X size={22} />
            </button>
            <div className="mm-victory-body" key={round}>
                <div className="mm-trophy-wrap">
                    <motion.svg
                        aria-hidden="true"
                        className="mm-rays"
                        width="260"
                        height="260"
                        viewBox="0 0 260 260"
                        animate={calm ? undefined : { rotate: 360 }}
                        transition={{
                            duration: 14,
                            repeat: Infinity,
                            ease: 'linear',
                        }}
                    >
                        <g fill="#f2b632" opacity="0.18">
                            <path d="M130 130 L120 0 L140 0Z" />
                            <path d="M130 130 L120 260 L140 260Z" />
                            <path d="M130 130 L0 120 L0 140Z" />
                            <path d="M130 130 L260 120 L260 140Z" />
                            <path d="M130 130 L30 30 L44 22Z" />
                            <path d="M130 130 L230 230 L216 238Z" />
                            <path d="M130 130 L230 30 L238 44Z" />
                            <path d="M130 130 L30 230 L22 216Z" />
                        </g>
                    </motion.svg>
                    <motion.span
                        className="mm-trophy"
                        initial={{ scale: 0.3, rotate: -12, opacity: 0 }}
                        animate={{
                            scale: [0.3, 1.12, 1],
                            rotate: [-12, 4, 0],
                            opacity: [0, 1, 1],
                        }}
                        transition={{
                            duration: 0.9,
                            times: [0, 0.6, 1],
                            ease: 'easeOut',
                        }}
                    >
                        <Emoji name="trophy" size={170} />
                    </motion.span>
                </div>
                <motion.span className="mm-victory-kicker" {...slide(0.4)}>
                    Missão cumprida
                </motion.span>
                <motion.h1
                    className="mm-victory-title"
                    {...slide(0.6)}
                    animate={{
                        y: 0,
                        opacity: 1,
                        textShadow: calm
                            ? undefined
                            : [
                                  '0 0 0 rgba(242,182,50,0)',
                                  '0 0 24px rgba(242,182,50,.8)',
                                  '0 0 0 rgba(242,182,50,0)',
                              ],
                    }}
                    transition={{
                        y: { duration: 0.7, delay: 0.6 },
                        opacity: { duration: 0.7, delay: 0.6 },
                        textShadow: {
                            duration: 2,
                            repeat: Infinity,
                            ease: 'easeInOut',
                        },
                    }}
                >
                    {challenge.modo === 'individual'
                        ? hits.length > 1
                            ? `${hits.length} escolas bateram a meta!`
                            : `${name} bateu a meta!`
                        : challenge.tipo === 'corrida'
                          ? `${name} pousou na Lua!`
                          : `${name} venceu!`}
                </motion.h1>
                <motion.p className="mm-victory-sub" {...slide(0.8)}>
                    {challenge.titulo}
                    {winner.alcancado_em && (
                        <> · chegou em {formatDateTime(winner.alcancado_em)}</>
                    )}
                    {winner.pontos > 0 && (
                        <>
                            {' '}
                            ·{' '}
                            <strong>
                                +{winner.pontos}{' '}
                                {winner.pontos === 1 ? 'ponto' : 'pontos'}
                            </strong>{' '}
                            no ranking do mês
                        </>
                    )}
                </motion.p>
                {others.length > 0 && (
                    <motion.div className="mm-victory-chips" {...slide(1)}>
                        {others.map((row) => (
                            <span key={row.key}>
                                <strong>
                                    {challenge.modo === 'individual'
                                        ? 'Meta batida'
                                        : `${row.posicao}º lugar`}
                                </strong>{' '}
                                {bySeller
                                    ? row.rotulo.split(' · ')[0]
                                    : row.rotulo}{' '}
                                · +{row.pontos}
                            </span>
                        ))}
                    </motion.div>
                )}
                <motion.div className="mm-victory-actions" {...slide(1.2)}>
                    <a
                        className="mm-btn-gold"
                        href={`/desafios/${challenge.id}#torcida`}
                        onClick={onClose}
                    >
                        <Emoji name="party" size={20} /> Mandar parabéns
                    </a>
                    <button
                        className="mm-btn-ghost"
                        onClick={() => setRound((value) => value + 1)}
                        type="button"
                    >
                        <RotateCcw size={18} /> Repetir animação
                    </button>
                </motion.div>
            </div>
        </motion.div>
    );
}

/** Mostra a vitória uma única vez por navegador para cada desafio. */
export function useVictory(challenge: Challenge | null) {
    const [open, setOpen] = useState(false);

    useEffect(() => {
        if (!challenge) {
            return;
        }
        const key = `mm-vitoria-${challenge.id}`;
        if (window.localStorage.getItem(key)) {
            return;
        }
        window.localStorage.setItem(key, '1');
        setOpen(true);
    }, [challenge]);

    return { open, show: () => setOpen(true), close: () => setOpen(false) };
}

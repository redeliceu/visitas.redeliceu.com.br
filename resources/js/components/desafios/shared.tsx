import '@fontsource/inter/400.css';
import '@fontsource/inter/600.css';
import '@fontsource/inter/700.css';
import '@fontsource/inter/800.css';
import '@fontsource/space-grotesk/500.css';
import '@fontsource/space-grotesk/700.css';
import { Icon } from '@iconify/react';
import { Target, Users } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { EmojiName } from './emojis';
import { emojis } from './emojis';

export type ChallengeRow = {
    key: string;
    unidade_id: number | null;
    rotulo: string;
    /** Meta da escola na missão individual; null nas gerais. */
    meta: number | null;
    /** Null para quem não é master: só o percentual é exibido (D-048). */
    valor: number | null;
    posicao: number;
    pontos: number;
    progresso: number;
    chegou: boolean;
    alcancado_em: string | null;
    /** Conversões: quantos tinham chance de converter e a taxa em %. */
    base?: number | null;
    taxa?: number | null;
    /** Missão individual com vendedores: quem mais se destaca na escola. */
    destaque?: {
        nome: string;
        valor: number | null;
        base: number | null;
        taxa: number | null;
    } | null;
};

export type ChallengeStatus =
    | 'agendado'
    | 'ativo'
    | 'em_apuracao'
    | 'encerrado'
    | 'cancelado';

export type Challenge = {
    id: number;
    titulo: string;
    tipo:
        | 'meta_unidade'
        | 'corrida'
        | 'mais_matriculas'
        | 'mais_visitas'
        | 'melhor_vendedor'
        | 'conversao_visita_matricula'
        | 'conversao_lead_visita';
    /** Individual: cada escola contra a própria meta. Geral: todas disputam entre si. */
    modo: 'individual' | 'geral';
    alvo: number | null;
    pontos: number;
    premio: string | null;
    inicio: string;
    fim: string;
    status: ChallengeStatus;
    oficial: boolean;
    congelado_em: string | null;
    terminou_em: string | null;
    resultado_oficial_em: string | null;
    unidade: string;
    /** Vendedores disputam no placar (opção "considerar vendedores" ou tipo antigo). */
    por_vendedor: boolean;
    conversao: boolean;
    disputa_destaque: string | null;
    rows: ChallengeRow[];
};

export type Reaction = { tipo: string; total: number; minha: boolean };

export const statusLabels: Record<ChallengeStatus, string> = {
    agendado: 'Em breve',
    ativo: 'Valendo!',
    em_apuracao: 'Em conferência',
    encerrado: 'Resultado oficial',
    cancelado: 'Cancelado',
};

export const reactionStyles: Record<
    string,
    { emoji: EmojiName; label: string; color: string }
> = {
    foguete: { emoji: 'rocket', label: 'Foguete', color: '#75b9ef' },
    fogo: { emoji: 'fire', label: 'Fogo', color: '#e0792c' },
    palmas: { emoji: 'clap', label: 'Palmas', color: '#f2b632' },
    estrela: { emoji: 'star', label: 'Estrela', color: '#f2d36b' },
};

/** Emoji colorido (Fluent Emoji, MIT) desenhado pelo Iconify, sem depender de fonte do sistema. */
export function Emoji({
    name,
    size = 20,
    label,
    className,
}: {
    name: EmojiName;
    size?: number;
    label?: string;
    className?: string;
}) {
    return (
        <Icon
            aria-hidden={label ? undefined : true}
            aria-label={label}
            className={className}
            height={size}
            icon={emojis[name]}
            role={label ? 'img' : undefined}
            width={size}
        />
    );
}

export const medalEmojis: EmojiName[] = ['medal1', 'medal2', 'medal3', 'medal'];

/** Cores dos foguetes por raia, na ordem do esboço (corpo e asas). */
export const laneColors = [
    { body: '#c9dcff', wing: '#75b9ef' },
    { body: '#75b9ef', wing: '#2f7fc1' },
    { body: '#e0792c', wing: '#f2b632' },
    { body: '#8fd3c1', wing: '#2a8f7b' },
    { body: '#f2b632', wing: '#e0792c' },
];

export const medalColors = ['#f2b632', '#c9dcff', '#e0b48a', '#75b9ef'];

export function formatDateTime(value: string | null): string {
    if (!value) {
        return '—';
    }

    return new Date(value).toLocaleString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: DESAFIOS_TIMEZONE,
    });
}

export function formatDate(value: string): string {
    return new Date(value).toLocaleDateString('pt-BR', {
        day: '2-digit',
        month: '2-digit',
        timeZone: DESAFIOS_TIMEZONE,
    });
}

/** Os desafios valem no horário de Brasília, qualquer que seja o fuso do computador. */
export const DESAFIOS_TIMEZONE = 'America/Sao_Paulo';

/** Hoje em Brasília, como data local (meia-noite) para somar dias e meses. */
export function todayInBrasilia(): Date {
    const [year, month, day] = new Intl.DateTimeFormat('en-CA', {
        timeZone: DESAFIOS_TIMEZONE,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    })
        .format(new Date())
        .split('-')
        .map(Number);

    return new Date(year, month - 1, day);
}

export function relativeTime(value: string): string {
    const minutes = Math.round(
        (Date.now() - new Date(value).getTime()) / 60000,
    );
    if (minutes < 1) {
        return 'agora';
    }
    if (minutes < 60) {
        return `há ${minutes} min`;
    }
    const hours = Math.round(minutes / 60);
    if (hours < 24) {
        return `há ${hours} h`;
    }

    return formatDateTime(value);
}

export function singular(unidade: string): string {
    return unidade.replace(/s$/, '');
}

export type ClockPart = { v: string; l: string };

function clockParts(target: string): { parts: ClockPart[]; seconds: number } {
    const diff = Math.max(0, new Date(target).getTime() - Date.now());
    const pad = (value: number) => String(value).padStart(2, '0');

    return {
        seconds: Math.floor(diff / 1000),
        parts: [
            { v: pad(Math.floor(diff / 86400000)), l: 'dias' },
            { v: pad(Math.floor((diff % 86400000) / 3600000)), l: 'h' },
            { v: pad(Math.floor((diff % 3600000) / 60000)), l: 'min' },
            { v: pad(Math.floor((diff % 60000) / 1000)), l: 's' },
        ],
    };
}

/** Relógio regressivo que atualiza a cada segundo. */
export function useClock(target: string | null) {
    const [clock, setClock] = useState(() =>
        target ? clockParts(target) : null,
    );

    useEffect(() => {
        if (!target) {
            setClock(null);

            return;
        }
        setClock(clockParts(target));
        const timer = window.setInterval(
            () => setClock(clockParts(target)),
            1000,
        );

        return () => window.clearInterval(timer);
    }, [target]);

    return clock;
}

/** Alvo do relógio conforme o status: início (agendado) ou fim (valendo). */
export function clockTarget(challenge: Challenge | null): string | null {
    if (!challenge) {
        return null;
    }
    if (challenge.status === 'agendado') {
        return challenge.inicio;
    }
    if (challenge.status === 'ativo') {
        return challenge.fim;
    }
    if (challenge.status === 'em_apuracao') {
        return challenge.resultado_oficial_em;
    }

    return null;
}

export function clockCaption(challenge: Challenge | null): string {
    if (!challenge) {
        return '';
    }

    return (
        {
            agendado: 'Decola em',
            ativo: 'Tempo de missão',
            em_apuracao: 'Resultado oficial em',
            encerrado: 'Missão encerrada',
            cancelado: 'Missão cancelada',
        } as const
    )[challenge.status];
}

export function StatusChip({ status }: { status: ChallengeStatus }) {
    return (
        <span className={`mm-status mm-status-${status}`}>
            {status === 'ativo' && <span className="mm-live-dot" />}
            {statusLabels[status]}
        </span>
    );
}

export function pointsLabel(challenge: Challenge): string {
    if (challenge.tipo === 'melhor_vendedor') {
        return 'destaque individual';
    }
    if (challenge.modo === 'individual') {
        return `vale ${challenge.pontos} ${challenge.pontos === 1 ? 'ponto' : 'pontos'} por meta batida`;
    }

    return `vale ${challenge.pontos} ${challenge.pontos === 1 ? 'ponto' : 'pontos'}`;
}

export function pointsTable(points: number): string {
    return (
        (
            {
                1: 'só o 1º lugar pontua',
                3: '1º 3 · 2º 2 · 3º 1',
                5: '1º 5 · 2º 3 · 3º 1',
            } as Record<number, string>
        )[points] ?? ''
    );
}

/** Regra de pontos em uma frase, conforme o formato da missão. */
export function scoringRule(challenge: Challenge): string {
    if (challenge.tipo === 'melhor_vendedor') {
        return 'Não soma pontos para a unidade';
    }
    if (challenge.modo === 'individual') {
        return `Cada escola que bater a própria meta leva ${challenge.pontos} ${challenge.pontos === 1 ? 'ponto' : 'pontos'}`;
    }

    return challenge.por_vendedor
        ? `${pointsTable(challenge.pontos)} · pela unidade do melhor vendedor`
        : pointsTable(challenge.pontos);
}

/** Escolas que bateram a meta numa missão individual. */
export function goalHits(challenge: Challenge): ChallengeRow[] {
    return challenge.modo === 'individual'
        ? challenge.rows.filter((row) => row.chegou)
        : [];
}

export function ModeChip({ modo }: { modo: Challenge['modo'] }) {
    return (
        <span className={`mm-mode mm-mode-${modo}`}>
            {modo === 'individual' ? (
                <>
                    <Target size={12} /> Individual
                </>
            ) : (
                <>
                    <Users size={12} /> Geral
                </>
            )}
        </span>
    );
}

/** Desafio em destaque na arena: corrida valendo, depois qualquer valendo, depois o próximo. */
export function featuredChallenge(challenges: Challenge[]): Challenge | null {
    return (
        challenges.find((c) => c.status === 'ativo' && c.tipo === 'corrida') ??
        challenges.find(
            (c) => c.status === 'ativo' && c.tipo !== 'melhor_vendedor',
        ) ??
        challenges.find((c) => c.status === 'ativo') ??
        challenges.find((c) => c.status === 'em_apuracao') ??
        challenges[0] ??
        null
    );
}

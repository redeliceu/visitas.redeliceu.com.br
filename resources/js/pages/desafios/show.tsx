import { router, useForm, usePoll } from '@inertiajs/react';
import {
    ArrowLeft,
    ClipboardCheck,
    Gift,
    MessageCircle,
    Send,
    Sparkles,
    Trash2,
    Zap,
} from 'lucide-react';
import { AnimatePresence, motion, MotionConfig } from 'motion/react';
import type { FormEvent } from 'react';
import {
    ClockBlocks,
    RaceTrack,
    ReactionBar,
    useVictory,
    VictoryOverlay,
} from '@/components/desafios/arena';
import type { Challenge, Reaction } from '@/components/desafios/shared';
import {
    Emoji,
    formatDate,
    formatDateTime,
    ModeChip,
    pointsLabel,
    relativeTime,
    scoringRule,
    singular,
    StatusChip,
} from '@/components/desafios/shared';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type Lance = { key: string; rotulo: string; em: string };
type Comment = {
    id: number;
    texto: string;
    autor: string;
    em: string | null;
    pode_remover: boolean;
};
type Audit = {
    rows: Array<{
        key: string;
        rotulo: string;
        registros: Array<{
            id: number;
            em: string;
            fonte: 'sistema' | 'planilha' | 'linha';
            aluno: string;
            vendedor: string;
        }>;
    }>;
    descartes: Record<string, number>;
    sem_vendedor: number;
};
type Props = {
    auth: Auth;
    units: Array<{ id: number; nome: string }>;
    selectedUnitId: number | null;
    challenge: Challenge;
    lances: Lance[];
    comments: Comment[];
    reactions: Reaction[];
    audit: Audit | null;
    canManage: boolean;
};

const descarteLabels: Record<string, string> = {
    canceladas: 'Matrículas canceladas',
    duplicadas: 'Duplicadas do mesmo aluno',
    reativadas_fora_do_periodo: 'Reativadas de antes do período',
    importadas: 'Visitas importadas de planilha',
    lancadas_fora_do_prazo: 'Lançadas fora do prazo',
};

const tipoRegras: Record<Challenge['tipo'], string> = {
    meta_unidade:
        'Missão individual: cada escola persegue a própria meta (de matrículas ou de visitas, conforme a missão). Toda escola que bater a meta no período leva os pontos.',
    corrida:
        'Vence quem chegar primeiro à meta de matrículas. Empate no número vai para quem chegou antes.',
    mais_matriculas:
        'Vence quem tiver mais matrículas ativas criadas no período. Empate vai para quem chegou primeiro ao número.',
    mais_visitas:
        'Vence quem tiver mais visitas com "Data Visita" no período, em qualquer status, lançadas na planilha até 24 h após o fim. Mesma família na mesma visita conta 1.',
    melhor_vendedor:
        'Ranking de vendedores por matrículas no período. É destaque individual: não soma pontos para a unidade.',
    conversao_visita_matricula:
        'Vence quem converteu mais visitas do período (pela "Data Visita") em matrícula: "Matriculado" na planilha ou matrícula ativa no sistema. A taxa (matrículas sobre visitas) desempata e aparece ao lado do volume.',
    conversao_lead_visita:
        'Vence quem teve mais visitas com "Data Visita" no período, lançadas até 24 h após o fim. A taxa (visitas sobre contatos do período somados aos que visitaram) desempata e nunca passa de 100%.',
};

export default function DesafioShow({
    auth,
    units,
    selectedUnitId,
    challenge,
    lances,
    comments,
    reactions,
    audit,
    canManage,
}: Props) {
    usePoll(60000, { only: ['challenge', 'lances', 'comments', 'reactions'] });
    const form = useForm({ texto: '' });
    const winner = challenge.rows.find(
        (row) => row.posicao === 1 && row.pontos > 0,
    );
    const victory = useVictory(
        challenge.status === 'encerrado' && winner ? challenge : null,
    );
    const canCancel =
        canManage &&
        challenge.status !== 'encerrado' &&
        challenge.status !== 'cancelado';

    function submitComment(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(`/desafios/${challenge.id}/comentarios`, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    function removeComment(id: number) {
        router.delete(`/desafios/comentarios/${id}`, { preserveScroll: true });
    }

    function cancel() {
        if (
            window.confirm(
                'Cancelar este desafio? Nenhum ponto será distribuído e a ação não pode ser desfeita.',
            )
        ) {
            router.post(`/desafios/${challenge.id}/cancelar`);
        }
    }

    return (
        <VisitLayout
            active="desafios"
            auth={auth}
            fullBleed
            selectedUnitId={selectedUnitId}
            title="Desafios"
            units={units}
        >
            <MotionConfig reducedMotion="user">
                <div className="mm-arena">
                    <div className="mm-main">
                        <a className="mm-back" href="/desafios">
                            <ArrowLeft size={16} /> Voltar à arena
                        </a>
                        <section className="mm-hero">
                            <div className="mm-hero-copy">
                                <span className="mm-kicker">
                                    {formatDate(challenge.inicio)} a{' '}
                                    {formatDate(challenge.fim)} ·{' '}
                                    {pointsLabel(challenge)}
                                </span>
                                <h1>{challenge.titulo}</h1>
                                <p>{tipoRegras[challenge.tipo]}</p>
                                <span className="mm-race-note">
                                    <StatusChip status={challenge.status} />
                                    <ModeChip modo={challenge.modo} />
                                    {challenge.oficial
                                        ? 'Resultado oficial e congelado.'
                                        : challenge.status === 'em_apuracao'
                                          ? `Em conferência até ${formatDateTime(challenge.resultado_oficial_em)}.`
                                          : 'Placar provisório, atualizado a cada minuto.'}
                                </span>
                            </div>
                            <div className="mm-hero-side">
                                <ClockBlocks challenge={challenge} />
                                {challenge.status === 'encerrado' && winner && (
                                    <button
                                        className="mm-btn-gold"
                                        onClick={victory.show}
                                        type="button"
                                    >
                                        <Sparkles size={18} /> Ver comemoração
                                    </button>
                                )}
                                {canCancel && (
                                    <button
                                        className="mm-btn-danger"
                                        onClick={cancel}
                                        type="button"
                                    >
                                        Cancelar desafio
                                    </button>
                                )}
                            </div>
                        </section>

                        <RaceTrack challenge={challenge} />

                        <div className="mm-cards">
                            <section
                                className="mm-card mm-card-turbo"
                                aria-label="Prêmio"
                            >
                                <span className="mm-kicker">
                                    <Gift size={14} />{' '}
                                    {challenge.premio
                                        ? 'Prêmio da missão'
                                        : 'Pontuação'}
                                </span>
                                <h2>
                                    {challenge.premio ??
                                        (challenge.tipo === 'melhor_vendedor'
                                            ? 'Destaque da rede'
                                            : `${challenge.pontos} ${challenge.pontos === 1 ? 'ponto' : 'pontos'} ${challenge.modo === 'individual' ? 'por meta batida' : 'no ranking'}`)}
                                </h2>
                                <p>
                                    {scoringRule(challenge)}. O resultado fica
                                    oficial 24 h depois do fim, após a
                                    conferência.
                                </p>
                            </section>

                            <section
                                className="mm-card"
                                aria-label="Torcida"
                                id="torcida"
                            >
                                <span className="mm-kicker">
                                    <Sparkles size={14} /> Torcida
                                </span>
                                <h2>Reações ao vivo</h2>
                                <p>
                                    Cada reação sobe como bolha. Toque de novo
                                    para desfazer.
                                </p>
                                <ReactionBar
                                    challengeId={challenge.id}
                                    reactions={reactions}
                                />
                            </section>

                            {/* Lance a lance permitiria contar o realizado (D-048). */}
                            {canManage && (
                                <section
                                    className="mm-card"
                                    aria-label="Últimos lances"
                                >
                                    <span className="mm-kicker">
                                        <Zap size={14} /> Últimos lances
                                    </span>
                                    {lances.length === 0 ? (
                                        <p>Nenhum lance ainda.</p>
                                    ) : (
                                        <ul className="mm-feed">
                                            <AnimatePresence initial={false}>
                                                {lances
                                                    .slice(0, 6)
                                                    .map((lance) => (
                                                        <motion.li
                                                            key={lance.key}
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
                                                                        lance.rotulo.split(
                                                                            ' · ',
                                                                        )[0]
                                                                    }
                                                                </strong>{' '}
                                                                +1{' '}
                                                                {singular(
                                                                    challenge.unidade,
                                                                )}
                                                                <small>
                                                                    {formatDateTime(
                                                                        lance.em,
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
                        </div>

                        <section className="mm-panel" aria-label="Comentários">
                            <h2>
                                <MessageCircle size={20} /> Resenha da missão
                            </h2>
                            <form
                                className="mm-comment-form"
                                onSubmit={submitComment}
                            >
                                <textarea
                                    aria-label="Comentário"
                                    maxLength={500}
                                    placeholder="Mande um recado para as unidades..."
                                    rows={2}
                                    value={form.data.texto}
                                    onChange={(event) =>
                                        form.setData(
                                            'texto',
                                            event.target.value,
                                        )
                                    }
                                />
                                <button
                                    className="mm-btn-gold"
                                    disabled={
                                        form.processing ||
                                        form.data.texto.trim() === ''
                                    }
                                    type="submit"
                                >
                                    <Send size={16} /> Enviar
                                </button>
                            </form>
                            {form.errors.texto && (
                                <span className="field-error">
                                    {form.errors.texto}
                                </span>
                            )}
                            <ul className="mm-comments">
                                {comments.length === 0 && (
                                    <li className="mm-empty">
                                        Seja o primeiro a comentar.
                                    </li>
                                )}
                                <AnimatePresence initial={false}>
                                    {comments.map((comment) => (
                                        <motion.li
                                            key={comment.id}
                                            layout
                                            initial={{ y: -10, opacity: 0 }}
                                            animate={{ y: 0, opacity: 1 }}
                                            exit={{ opacity: 0, height: 0 }}
                                        >
                                            <span className="mm-avatar">
                                                {comment.autor
                                                    .charAt(0)
                                                    .toUpperCase()}
                                            </span>
                                            <div>
                                                <strong>{comment.autor}</strong>
                                                {comment.em && (
                                                    <small>
                                                        {relativeTime(
                                                            comment.em,
                                                        )}
                                                    </small>
                                                )}
                                                <p>{comment.texto}</p>
                                            </div>
                                            {comment.pode_remover && (
                                                <button
                                                    aria-label="Remover comentário"
                                                    className="mm-icon-btn"
                                                    onClick={() =>
                                                        removeComment(
                                                            comment.id,
                                                        )
                                                    }
                                                    type="button"
                                                >
                                                    <Trash2 size={16} />
                                                </button>
                                            )}
                                        </motion.li>
                                    ))}
                                </AnimatePresence>
                            </ul>
                        </section>

                        {audit && (
                            <section
                                className="mm-panel"
                                aria-label="Conferência"
                            >
                                <h2>
                                    <ClipboardCheck size={20} /> Conferência (só
                                    master)
                                </h2>
                                <p className="mm-empty">
                                    O que contou para cada participante e o que
                                    o sistema descartou pelas regras do
                                    regulamento.
                                </p>
                                <div className="mm-audit-discards">
                                    {Object.entries(audit.descartes).map(
                                        ([key, total]) => (
                                            <span key={key}>
                                                {descarteLabels[key] ?? key}:{' '}
                                                <strong>{total}</strong>
                                            </span>
                                        ),
                                    )}
                                    {challenge.por_vendedor && (
                                        <span>
                                            Sem vendedor vinculado:{' '}
                                            <strong>
                                                {audit.sem_vendedor}
                                            </strong>
                                        </span>
                                    )}
                                </div>
                                {audit.rows.map((row) => (
                                    <details key={row.key}>
                                        <summary>
                                            {row.rotulo} ·{' '}
                                            {row.registros.length}{' '}
                                            {challenge.unidade}
                                        </summary>
                                        <table>
                                            <thead>
                                                <tr>
                                                    <th>#</th>
                                                    <th>Aluno</th>
                                                    <th>Vendedor</th>
                                                    <th>Origem</th>
                                                    <th>Registrado em</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {row.registros.map(
                                                    (registro) => (
                                                        <tr
                                                            key={`${registro.fonte}-${registro.id}`}
                                                        >
                                                            <td>
                                                                {registro.id}
                                                            </td>
                                                            <td>
                                                                {registro.aluno}
                                                            </td>
                                                            <td>
                                                                {
                                                                    registro.vendedor
                                                                }
                                                            </td>
                                                            <td>
                                                                {registro.fonte ===
                                                                'linha'
                                                                    ? 'Planilha (Data Visita)'
                                                                    : registro.fonte ===
                                                                        'planilha'
                                                                      ? 'Planilha (lead)'
                                                                      : 'Sistema'}
                                                            </td>
                                                            <td>
                                                                {formatDateTime(
                                                                    registro.em,
                                                                )}
                                                            </td>
                                                        </tr>
                                                    ),
                                                )}
                                            </tbody>
                                        </table>
                                    </details>
                                ))}
                            </section>
                        )}
                    </div>
                </div>
                <AnimatePresence>
                    {victory.open && (
                        <VictoryOverlay
                            challenge={challenge}
                            onClose={victory.close}
                        />
                    )}
                </AnimatePresence>
            </MotionConfig>
        </VisitLayout>
    );
}

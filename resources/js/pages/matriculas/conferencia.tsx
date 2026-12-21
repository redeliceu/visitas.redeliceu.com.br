import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import DateCell from '@/components/visitas/DateCell';
import FamilyDrawer from '@/components/visitas/FamilyDrawer';
import PhoneCell from '@/components/visitas/PhoneCell';
import RecordModal, { Field } from '@/components/visitas/RecordModal';
import VisitLayout from '@/components/visitas/VisitLayout';
import { dateLabel } from '@/lib/dates';
import type { Auth } from '@/types/auth';

/**
 * Conferência da matrícula no Sponte (D-065): toda lead que passa a
 * Matriculado aparece aqui até o vendedor dizer se o aluno está no Sponte.
 */

type Unit = { id: number; nome: string };
type Suggestion = {
    contrato_id: number;
    data_matricula: string | null;
    situacao: string | null;
    criterio: 'nome_nasc' | 'contato';
};
type Check = {
    id: number;
    lead_id: number;
    responsavel: string | null;
    aluno: string | null;
    telefone: string | null;
    serie: string | null;
    unidade: string | null;
    vendedor: string | null;
    situacao: 'pendente' | 'no_sponte' | 'fora_do_sponte';
    motivo: string | null;
    observacao: string | null;
    matriculado_em: string;
    dias: number;
    conferido_em: string | null;
    conferido_por: string | null;
    sponte_contrato_id: number | null;
    sugestoes?: Suggestion[];
};
type Props = {
    auth: Auth;
    units: Unit[];
    selectedUnitId: number | null;
    pendentes: Check[];
    conferidas: Check[];
    motivos: string[];
    diasAlerta: number;
    conferidasDias: number;
    sugestoesAtivas: boolean;
};
type View = 'pendentes' | 'conferidas';

/**
 * Sugestão do contrato do Sponte (D-067): o sistema só sugere; a baixa é do
 * vendedor, com um clique.
 */
function SuggestionList({
    suggestions,
    busy,
    onConfirm,
}: {
    suggestions: Suggestion[];
    busy: boolean;
    onConfirm: (contractId: number) => void;
}) {
    if (suggestions.length === 0) {
        return (
            <small className="check-suggestion none">
                Nenhum contrato do Sponte encontrado.
            </small>
        );
    }

    return (
        <div className="check-suggestion">
            <small>
                {suggestions.length === 1
                    ? 'Possível contrato no Sponte:'
                    : `${suggestions.length} possíveis contratos no Sponte:`}
            </small>
            {suggestions.map((item) => (
                <button
                    className="btn btn-secondary check-suggestion-btn"
                    disabled={busy}
                    key={item.contrato_id}
                    onClick={() => onConfirm(item.contrato_id)}
                    title="Confirmar que é esta matrícula"
                    type="button"
                >
                    <i className="fas fa-link" aria-hidden="true" /> Contrato{' '}
                    {item.contrato_id}
                    {item.data_matricula
                        ? ` · ${dateLabel(item.data_matricula)}`
                        : ''}
                    {item.situacao ? ` · ${item.situacao}` : ''}
                    <span className="check-suggestion-why">
                        {item.criterio === 'nome_nasc'
                            ? 'nome e nascimento batem'
                            : 'nome e contato batem'}
                    </span>
                </button>
            ))}
        </div>
    );
}

export default function Conferencia({
    auth,
    units,
    selectedUnitId,
    pendentes,
    conferidas,
    motivos,
    diasAlerta,
    conferidasDias,
    sugestoesAtivas,
}: Props) {
    const [view, setView] = useState<View>('pendentes');
    const [fichaLeadId, setFichaLeadId] = useState<number | null>(null);
    const [notInSponte, setNotInSponte] = useState<Check | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);
    const form = useForm({
        situacao: 'fora_do_sponte',
        motivo: '',
        observacao: '',
    });
    const isSeller = auth.user?.role === 'atendimento';
    const showUnit = selectedUnitId === null && units.length > 1;
    const rows = view === 'pendentes' ? pendentes : conferidas;
    const late = pendentes.filter((row) => row.dias > diasAlerta).length;

    function confirm(row: Check, contractId: number | null = null) {
        setBusyId(row.id);
        router.patch(
            `/matriculas/conferencia/${row.id}`,
            contractId === null
                ? { situacao: 'no_sponte' }
                : { situacao: 'no_sponte', sponte_contrato_id: contractId },
            { preserveScroll: true, onFinish: () => setBusyId(null) },
        );
    }

    function openNotInSponte(row: Check) {
        form.setData({
            situacao: 'fora_do_sponte',
            motivo: row.motivo ?? '',
            observacao: row.observacao ?? '',
        });
        form.clearErrors();
        setNotInSponte(row);
    }

    function submitNotInSponte(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();

        if (notInSponte) {
            form.patch(`/matriculas/conferencia/${notInSponte.id}`, {
                preserveScroll: true,
                onSuccess: () => setNotInSponte(null),
            });
        }
    }

    return (
        <VisitLayout
            active="conferencia-matriculas"
            auth={auth}
            selectedUnitId={selectedUnitId}
            title="Conferir matrículas"
            units={units}
        >
            <div className="es-header">
                <div>
                    <h1>Conferir matrículas</h1>
                    <div className="es-sub">
                        Toda família marcada como Matriculado aparece aqui.
                        Confira no Sponte se o aluno já está lá e dê baixa.
                    </div>
                </div>
            </div>

            <div
                aria-label="Quais matrículas mostrar"
                className="view-chips"
                role="group"
            >
                <button
                    aria-pressed={view === 'pendentes'}
                    className={`view-chip${late > 0 ? ' warn' : ''}`}
                    onClick={() => setView('pendentes')}
                    type="button"
                >
                    Para conferir <b>{pendentes.length}</b>
                </button>
                <button
                    aria-pressed={view === 'conferidas'}
                    className="view-chip"
                    onClick={() => setView('conferidas')}
                    type="button"
                >
                    Conferidas nos últimos {conferidasDias} dias{' '}
                    <b>{conferidas.length}</b>
                </button>
            </div>

            {view === 'pendentes' && late > 0 && (
                <p className="visit-notice warning">
                    {late}{' '}
                    {late === 1
                        ? 'matrícula está sem conferência'
                        : 'matrículas estão sem conferência'}{' '}
                    há mais de {diasAlerta} dias.
                </p>
            )}

            <div className="es-panel es-table-wrap">
                <table className="es-table">
                    <thead>
                        <tr>
                            <th>Matriculado em</th>
                            {showUnit && <th>Unidade</th>}
                            <th>Responsável</th>
                            <th>Aluno</th>
                            <th>Telefone</th>
                            {!isSeller && <th>Vendedor</th>}
                            <th>
                                {view === 'pendentes'
                                    ? 'Situação'
                                    : 'Conferido'}
                            </th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length === 0 && (
                            <tr>
                                <td className="es-empty" colSpan={8}>
                                    {view === 'pendentes'
                                        ? 'Nenhuma matrícula para conferir.'
                                        : 'Nenhuma matrícula conferida no período.'}
                                </td>
                            </tr>
                        )}
                        {rows.map((row) => (
                            <tr key={row.id}>
                                <td>
                                    <span
                                        className={`date-cell${view === 'pendentes' && row.dias > diasAlerta ? ' late' : ''}`}
                                    >
                                        <DateCell value={row.matriculado_em} />
                                        {view === 'pendentes' && (
                                            <small>
                                                {row.dias === 0
                                                    ? 'hoje'
                                                    : `há ${row.dias} ${row.dias === 1 ? 'dia' : 'dias'}`}
                                            </small>
                                        )}
                                    </span>
                                </td>
                                {showUnit && <td>{row.unidade ?? '—'}</td>}
                                <td>{row.responsavel || '—'}</td>
                                <td>
                                    {[row.aluno, row.serie]
                                        .filter(Boolean)
                                        .join(' · ') || '—'}
                                </td>
                                <td>
                                    <PhoneCell value={row.telefone} />
                                </td>
                                {!isSeller && <td>{row.vendedor ?? '—'}</td>}
                                <td>
                                    {view === 'conferidas' ? (
                                        <span className="check-status ok">
                                            No Sponte ·{' '}
                                            {row.conferido_por ?? '—'}
                                        </span>
                                    ) : row.situacao === 'fora_do_sponte' ? (
                                        <span
                                            className="check-status off"
                                            title={row.observacao ?? undefined}
                                        >
                                            Fora do Sponte · {row.motivo}
                                        </span>
                                    ) : (
                                        <span className="check-status">
                                            Aguardando conferência
                                        </span>
                                    )}
                                    {view === 'pendentes' &&
                                        sugestoesAtivas && (
                                            <SuggestionList
                                                busy={busyId === row.id}
                                                onConfirm={(contractId) =>
                                                    confirm(row, contractId)
                                                }
                                                suggestions={
                                                    row.sugestoes ?? []
                                                }
                                            />
                                        )}
                                </td>
                                <td className="check-actions">
                                    {view === 'pendentes' && (
                                        <>
                                            <button
                                                className="btn btn-primary es-row-primary"
                                                disabled={busyId === row.id}
                                                onClick={() => confirm(row)}
                                                type="button"
                                            >
                                                <i
                                                    className="fas fa-check"
                                                    aria-hidden="true"
                                                />{' '}
                                                Está no Sponte
                                            </button>{' '}
                                            <button
                                                className="btn btn-secondary"
                                                onClick={() =>
                                                    openNotInSponte(row)
                                                }
                                                type="button"
                                            >
                                                Não está
                                            </button>{' '}
                                        </>
                                    )}
                                    <button
                                        aria-label="Abrir ficha da família"
                                        className="btn btn-secondary es-icon-action"
                                        onClick={() =>
                                            setFichaLeadId(row.lead_id)
                                        }
                                        title="Abrir ficha da família"
                                        type="button"
                                    >
                                        <i
                                            className="fas fa-address-card"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {notInSponte && (
                <RecordModal
                    onClose={() => setNotInSponte(null)}
                    onSubmit={submitNotInSponte}
                    processing={form.processing}
                    submitLabel="Salvar"
                    title={`Aluno fora do Sponte: ${notInSponte.responsavel ?? ''}`}
                >
                    <p className="es-sub">
                        A matrícula continua na lista até o aluno entrar no
                        Sponte. Se a família desistiu, marque a família como
                        perdida pela ficha.
                    </p>
                    <Field error={form.errors.motivo} label="Motivo">
                        <select
                            onChange={(event) =>
                                form.setData('motivo', event.target.value)
                            }
                            required
                            value={form.data.motivo}
                        >
                            <option value="">Selecione</option>
                            {motivos.map((motivo) => (
                                <option key={motivo} value={motivo}>
                                    {motivo}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field error={form.errors.observacao} label="Observação">
                        <textarea
                            maxLength={500}
                            onChange={(event) =>
                                form.setData('observacao', event.target.value)
                            }
                            rows={3}
                            value={form.data.observacao}
                        />
                    </Field>
                </RecordModal>
            )}

            {fichaLeadId !== null && (
                <FamilyDrawer
                    isSeller={isSeller}
                    leadId={fichaLeadId}
                    onClose={() => setFichaLeadId(null)}
                />
            )}
        </VisitLayout>
    );
}

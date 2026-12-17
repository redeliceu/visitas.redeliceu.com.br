import { router } from '@inertiajs/react';
import { useState } from 'react';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type Unit = { id: number; nome: string };
type Linha = {
    linha: number;
    motivo: string;
    responsavel: string | null;
    aluno: string | null;
    telefone: string | null;
    /** Coluna STATUS da planilha; ausente em sincronizações antigas. */
    status?: string | null;
};
type Sync = {
    unidade_id: number;
    unidade: string;
    sincronizacao: {
        executada_em: string;
        situacao: 'ok' | 'erro';
        erro: string | null;
        criadas: number;
        completadas: number;
        linhas: Linha[];
    } | null;
};
type Props = {
    auth: Auth;
    units: Unit[];
    selectedUnitId: number | null;
    syncs: Sync[];
    canSync: boolean;
};

const dateTime = new Intl.DateTimeFormat('pt-BR', {
    dateStyle: 'short',
    timeStyle: 'short',
});

export default function PlanilhaPendencias({
    auth,
    units,
    selectedUnitId,
    syncs,
    canSync,
}: Props) {
    const [syncing, setSyncing] = useState<number | null>(null);

    function syncNow(unitId: number) {
        setSyncing(unitId);
        router.post(
            '/planilha/sincronizar',
            { unidade_id: unitId },
            { preserveScroll: true, onFinish: () => setSyncing(null) },
        );
    }

    const total = syncs.reduce(
        (sum, sync) => sum + (sync.sincronizacao?.linhas.length ?? 0),
        0,
    );

    return (
        <VisitLayout
            active="planilha-pendencias"
            auth={auth}
            selectedUnitId={selectedUnitId}
            title="Pendências da planilha"
            units={units}
        >
            <div className="es-header">
                <div>
                    <h1>Pendências da planilha</h1>
                    <div className="es-sub">
                        Linhas da Planilha Google que não entraram no sistema na
                        última sincronização. A planilha é lida a cada 15
                        minutos quando muda (das 07:00 às 21:00) e sempre vale
                        mais que o sistema. Corrija na planilha ou use
                        Sincronizar agora.
                    </div>
                </div>
                <div className="es-header-actions">
                    <span className={`pp-total${total > 0 ? ' warn' : ''}`}>
                        {total === 0
                            ? 'Nada pendente'
                            : `${total} ${total === 1 ? 'linha pendente' : 'linhas pendentes'}`}
                    </span>
                    {canSync && total > 0 && syncs.length > 1 && (
                        <a
                            className="btn btn-secondary"
                            href="/planilha/pendencias/pdf"
                        >
                            <i aria-hidden="true" className="fas fa-file-pdf" />{' '}
                            PDF de todas as unidades
                        </a>
                    )}
                </div>
            </div>

            {syncs.length === 0 && (
                <div className="es-empty">
                    Nenhuma unidade com planilha vinculada.
                </div>
            )}

            {syncs.map(({ unidade_id, unidade, sincronizacao: sync }) => (
                <section className="es-panel pp-unit" key={unidade_id}>
                    <div className="pp-unit-head">
                        <h2>{unidade}</h2>
                        {sync ? (
                            <span className="pp-meta">
                                Última sincronização{' '}
                                {dateTime.format(new Date(sync.executada_em))}
                                {sync.situacao === 'ok' &&
                                    ` · ${sync.criadas} novas · ${sync.completadas} completadas`}
                            </span>
                        ) : (
                            <span className="pp-meta">
                                Ainda não sincronizada
                            </span>
                        )}
                        {canSync && (
                            <div className="es-header-actions">
                                {sync &&
                                    (sync.linhas.length > 0 ||
                                        sync.situacao === 'erro') && (
                                        <a
                                            className="btn btn-secondary"
                                            href={`/planilha/pendencias/pdf?unidade_id=${unidade_id}`}
                                        >
                                            <i
                                                aria-hidden="true"
                                                className="fas fa-file-pdf"
                                            />{' '}
                                            Baixar PDF
                                        </a>
                                    )}
                                <button
                                    className="btn btn-secondary"
                                    disabled={syncing !== null}
                                    onClick={() => syncNow(unidade_id)}
                                    type="button"
                                >
                                    <i
                                        aria-hidden="true"
                                        className={`fas fa-rotate${syncing === unidade_id ? ' fa-spin' : ''}`}
                                    />{' '}
                                    {syncing === unidade_id
                                        ? 'Sincronizando…'
                                        : 'Sincronizar agora'}
                                </button>
                            </div>
                        )}
                    </div>

                    {sync?.situacao === 'erro' && (
                        <p className="pp-alert">
                            <i
                                aria-hidden="true"
                                className="fas fa-circle-exclamation"
                            />{' '}
                            A planilha inteira não foi importada. {sync.erro}
                        </p>
                    )}

                    {sync?.situacao === 'ok' && sync.linhas.length === 0 && (
                        <p className="pp-ok">
                            <i
                                aria-hidden="true"
                                className="fas fa-circle-check"
                            />{' '}
                            Tudo certo: todas as linhas entraram.
                        </p>
                    )}

                    {sync && sync.linhas.length > 0 && (
                        <div className="es-table-wrap">
                            <table className="es-table pp-table">
                                <thead>
                                    <tr>
                                        <th>Linha</th>
                                        <th>Responsável</th>
                                        <th>Aluno</th>
                                        <th>Telefone</th>
                                        <th>Status</th>
                                        <th>Motivo</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {sync.linhas.map((linha) => (
                                        <tr
                                            key={`${linha.linha}-${linha.motivo}`}
                                        >
                                            <td data-label="Linha">
                                                <strong>{linha.linha}</strong>
                                            </td>
                                            <td data-label="Responsável">
                                                {linha.responsavel ?? '—'}
                                            </td>
                                            <td data-label="Aluno">
                                                {linha.aluno ?? '—'}
                                            </td>
                                            <td data-label="Telefone">
                                                {linha.telefone ?? '—'}
                                            </td>
                                            <td data-label="Status">
                                                {linha.status ? (
                                                    <span className="pp-status">
                                                        {linha.status}
                                                    </span>
                                                ) : (
                                                    '—'
                                                )}
                                            </td>
                                            <td
                                                className="pp-reason"
                                                data-label="Motivo"
                                            >
                                                {linha.motivo}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            ))}
        </VisitLayout>
    );
}

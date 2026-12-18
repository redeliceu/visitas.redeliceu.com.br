import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useCallback, useEffect, useState } from 'react';
import PhoneCell from '@/components/visitas/PhoneCell';
import { SheetBadge, useSheetSync } from '@/components/visitas/SheetSync';

/**
 * Ficha da família (Fase 2 da área do vendedor): gaveta lateral com a etapa,
 * um botão principal por etapa, linha do tempo única e dados editáveis no
 * lugar. Abre em Leads, Agendamentos e Visitas. O contato com a família
 * acontece na SellFlux; aqui só se registra (D-063).
 */

type Option = { id: number; nome: string };
type TimelineItem = {
    tipo: string;
    em: string;
    titulo: string;
    texto: string | null;
    autor: string | null;
};
type FamilyFile = {
    lead: {
        id: number;
        responsavel: string | null;
        aluno: string | null;
        telefone: string | null;
        telefone_secundario: string | null;
        email: string | null;
        unidade_id: number;
        unidade: string | null;
        vendedor: string | null;
        status: string | null;
        negociando: boolean;
        nao_responde: boolean;
        tipo_matricula: string | null;
        motivo_perda: string | null;
        serie: string | null;
        ciclo: string | null;
        turno: string | null;
        origem: string | null;
        canal_mkt: string | null;
        canal_contato: string | null;
        data: string | null;
        retorno_data: string | null;
        data_matricula: string | null;
        observacoes: string | null;
    };
    form: Record<string, string>;
    stage: string;
    stageLabel: string;
    path: { key: string; label: string }[];
    openAppointment: {
        id: number;
        data: string | null;
        horario: string | null;
    } | null;
    enrollableVisit: { id: number; data: string | null } | null;
    timeline: TimelineItem[];
    classes: {
        id: number;
        nome: string;
        periodo: string;
        vagas: number;
        da_serie: boolean;
    }[];
    canClaim: boolean;
    options: {
        series: Option[];
        shifts: Option[];
        statuses: Option[];
        motivosPerda: string[];
    };
};
type Panel = null | 'contact' | 'schedule' | 'enroll' | 'edit' | 'lose';

const pathOrder = ['novo', 'contato', 'agendado', 'visitou', 'matriculado'];

function dateLabel(value: string | null) {
    if (!value) {
        return '—';
    }

    const [year, month, day] = value.slice(0, 10).split('-');

    return `${day}/${month}/${year}`;
}

function whenLabel(value: string) {
    const [date, time] = value.split(' ');

    return `${dateLabel(date)}${time && time !== '00:00:00' ? ` ${time.slice(0, 5)}` : ''}`;
}

export default function FamilyDrawer({
    leadId,
    isSeller,
    onClose,
}: {
    leadId: number;
    isSeller: boolean;
    onClose: () => void;
}) {
    const [file, setFile] = useState<FamilyFile | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [panel, setPanel] = useState<Panel>(null);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [contact, setContact] = useState({ texto: '', proximo_retorno: '' });
    const [schedule, setSchedule] = useState({ data: '', horario: '' });
    const [classId, setClassId] = useState('');
    const [lossReason, setLossReason] = useState('');
    const [edit, setEdit] = useState<Record<string, string>>({});
    const sheetSync = useSheetSync(file?.lead.unidade_id);

    const load = useCallback(() => {
        setLoadError(null);
        fetch(`/leads/${leadId}/ficha`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json() as Promise<FamilyFile>;
            })
            .then((data) => {
                setFile(data);
                setEdit(data.form);
            })
            .catch(() =>
                setLoadError('Não foi possível abrir a ficha desta família.'),
            );
    }, [leadId]);

    useEffect(() => {
        load();
    }, [load]);

    useEffect(() => {
        function onKey(event: KeyboardEvent) {
            if (event.key === 'Escape') {
                onClose();
            }
        }

        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    function send(
        method: 'post' | 'put',
        url: string,
        data: Record<string, string | boolean | null>,
    ) {
        setBusy(true);
        setErrors({});
        router[method](url, data, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setPanel(null);
                setContact({ texto: '', proximo_retorno: '' });
                setSchedule({ data: '', horario: '' });
                setClassId('');
                load();
            },
            onError: (bag) => setErrors(bag),
            onFinish: () => setBusy(false),
        });
    }

    function statusId(name: string) {
        return String(
            file?.options.statuses.find((status) => status.nome === name)?.id ??
                '',
        );
    }

    function updateLead(overrides: Record<string, string>) {
        if (!file) {
            return;
        }

        send('put', `/leads/${file.lead.id}`, { ...file.form, ...overrides });
    }

    function submitContact(event: FormEvent) {
        event.preventDefault();
        send('post', `/leads/${leadId}/follow-ups`, {
            texto: contact.texto,
            proximo_retorno: contact.proximo_retorno || null,
            marcar_em_contato: file?.stage === 'novo',
        });
    }

    function submitSchedule(event: FormEvent) {
        event.preventDefault();
        send('post', `/leads/${leadId}/schedule`, schedule);
    }

    function submitEnroll(event: FormEvent) {
        event.preventDefault();

        if (file?.enrollableVisit) {
            send('post', `/visitas/${file.enrollableVisit.id}/matriculas`, {
                turma_id: classId || null,
            });
        }
    }

    function submitEdit(event: FormEvent) {
        event.preventDefault();
        updateLead(edit);
    }

    function primary() {
        if (!file) {
            return null;
        }

        switch (file.stage) {
            case 'novo':
                return {
                    label: 'Registrar 1º contato',
                    run: () => setPanel('contact'),
                };
            case 'contato':
                return {
                    label: 'Agendar visita',
                    run: () => setPanel('schedule'),
                };
            case 'agendado':
                return file.openAppointment
                    ? {
                          label: 'Registrar visita',
                          run: () =>
                              send(
                                  'post',
                                  `/agendamentos/${file.openAppointment?.id}/convert`,
                                  {},
                              ),
                      }
                    : {
                          label: 'Agendar visita',
                          run: () => setPanel('schedule'),
                      };
            case 'visitou':
                return file.enrollableVisit
                    ? { label: 'Matricular', run: () => setPanel('enroll') }
                    : {
                          label: 'Anotar contato',
                          run: () => setPanel('contact'),
                      };
            case 'perdido':
                return {
                    label: 'Reabrir',
                    run: () =>
                        updateLead({ status_id: statusId('Em contato') }),
                };
            default:
                return null;
        }
    }

    const main = primary();
    const final = file?.stage === 'matriculado' || file?.stage === 'perdido';
    const stageIndex = pathOrder.indexOf(file?.stage ?? '');
    const firstError = Object.values(errors)[0];

    return (
        <div className="fd" role="presentation">
            <button
                aria-label="Fechar ficha"
                className="fd-backdrop"
                onClick={onClose}
                tabIndex={-1}
                type="button"
            />
            <section
                aria-labelledby="fd-title"
                aria-modal="true"
                className="fd-panel"
                role="dialog"
            >
                {!file && (
                    <div className="fd-loading">
                        {loadError ?? 'Abrindo a ficha da família…'}
                        <button
                            className="btn btn-secondary"
                            onClick={onClose}
                            type="button"
                        >
                            Fechar
                        </button>
                    </div>
                )}
                {file && (
                    <>
                        <header className="fd-head">
                            <div>
                                <h2 id="fd-title">
                                    {file.lead.responsavel ||
                                        'Família sem nome'}
                                </h2>
                                <p>
                                    {[
                                        file.lead.aluno &&
                                            `Aluno: ${file.lead.aluno}`,
                                        file.lead.serie,
                                        file.lead.unidade,
                                        file.lead.vendedor
                                            ? `Vendedor: ${file.lead.vendedor}`
                                            : 'Na fila, sem vendedor',
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            </div>
                            <button
                                aria-label="Fechar"
                                className="es-close"
                                onClick={onClose}
                                type="button"
                            >
                                ×
                            </button>
                        </header>

                        <ol aria-label="Etapa da família" className="fd-path">
                            {file.path.map((step, index) => (
                                <li
                                    aria-current={
                                        step.key === file.stage
                                            ? 'step'
                                            : undefined
                                    }
                                    className={
                                        step.key === file.stage
                                            ? 'current'
                                            : stageIndex > index
                                              ? 'done'
                                              : ''
                                    }
                                    key={step.key}
                                >
                                    {step.label}
                                </li>
                            ))}
                        </ol>
                        {file.stage === 'perdido' && (
                            <p className="fd-lost">
                                Família marcada como perdida
                                {file.lead.motivo_perda
                                    ? ` · ${file.lead.motivo_perda}`
                                    : ''}
                                .
                            </p>
                        )}
                        {file.stage === 'matriculado' &&
                            file.lead.tipo_matricula && (
                                <p className="fd-tags">
                                    <span className="lead-flag">
                                        {file.lead.tipo_matricula === 'aluno'
                                            ? 'Já é aluno'
                                            : 'Rematrícula'}
                                    </span>
                                </p>
                            )}
                        {file.stage === 'contato' && (
                            <div
                                aria-label="Marcações da família"
                                className="fd-tags"
                                role="group"
                            >
                                {(
                                    [
                                        ['negociando', 'Negociando'],
                                        ['nao_responde', 'Não Responde'],
                                    ] as const
                                ).map(([key, label]) => (
                                    <button
                                        aria-pressed={file.lead[key]}
                                        className={`lead-flag-toggle${key === 'nao_responde' ? ' warn' : ''}`}
                                        disabled={busy}
                                        key={key}
                                        onClick={() =>
                                            updateLead({
                                                [key]: file.lead[key]
                                                    ? '0'
                                                    : '1',
                                            })
                                        }
                                        type="button"
                                    >
                                        {file.lead[key] ? '✓ ' : '+ '}
                                        {label}
                                    </button>
                                ))}
                            </div>
                        )}

                        <div className="fd-actions">
                            {main && (
                                <button
                                    className="btn btn-primary"
                                    disabled={busy}
                                    onClick={main.run}
                                    type="button"
                                >
                                    {main.label}
                                </button>
                            )}
                            {isSeller && file.canClaim && (
                                <button
                                    className="btn btn-secondary"
                                    disabled={busy}
                                    onClick={() =>
                                        send(
                                            'post',
                                            `/leads/${leadId}/claim`,
                                            {},
                                        )
                                    }
                                    type="button"
                                >
                                    Assumir
                                </button>
                            )}
                            {main?.label !== 'Anotar contato' &&
                                main?.label !== 'Registrar 1º contato' && (
                                    <button
                                        className="btn btn-secondary"
                                        onClick={() => setPanel('contact')}
                                        type="button"
                                    >
                                        Anotar contato
                                    </button>
                                )}
                            {!final && main?.label !== 'Agendar visita' && (
                                <button
                                    className="btn btn-secondary"
                                    onClick={() => setPanel('schedule')}
                                    type="button"
                                >
                                    {file.openAppointment
                                        ? 'Remarcar'
                                        : 'Agendar visita'}
                                </button>
                            )}
                            <button
                                className="btn btn-secondary"
                                onClick={() =>
                                    setPanel(panel === 'edit' ? null : 'edit')
                                }
                                type="button"
                            >
                                Editar dados
                            </button>
                            {!final && (
                                <button
                                    className="btn btn-secondary fd-danger"
                                    disabled={busy}
                                    onClick={() => {
                                        setLossReason('');
                                        setPanel('lose');
                                    }}
                                    type="button"
                                >
                                    Marcar como perdida
                                </button>
                            )}
                        </div>
                        {firstError && (
                            <p className="field-error fd-error" role="alert">
                                {firstError}
                            </p>
                        )}

                        {panel === 'contact' && (
                            <form className="fd-form" onSubmit={submitContact}>
                                <label>
                                    O que foi conversado
                                    <textarea
                                        onChange={(event) =>
                                            setContact({
                                                ...contact,
                                                texto: event.target.value,
                                            })
                                        }
                                        required
                                        rows={3}
                                        value={contact.texto}
                                    />
                                </label>
                                <label>
                                    Próximo retorno
                                    <input
                                        onChange={(event) =>
                                            setContact({
                                                ...contact,
                                                proximo_retorno:
                                                    event.target.value,
                                            })
                                        }
                                        type="date"
                                        value={contact.proximo_retorno}
                                    />
                                </label>
                                <FormButtons
                                    busy={busy}
                                    onCancel={() => setPanel(null)}
                                />
                            </form>
                        )}
                        {panel === 'schedule' && (
                            <form className="fd-form" onSubmit={submitSchedule}>
                                <label>
                                    <span className="field-label-row">
                                        Data da visita
                                        {sheetSync && <SheetBadge />}
                                    </span>
                                    <input
                                        onChange={(event) =>
                                            setSchedule({
                                                ...schedule,
                                                data: event.target.value,
                                            })
                                        }
                                        required
                                        type="date"
                                        value={schedule.data}
                                    />
                                </label>
                                <label>
                                    <span className="field-label-row">
                                        Horário
                                        {sheetSync && <SheetBadge />}
                                    </span>
                                    <input
                                        onChange={(event) =>
                                            setSchedule({
                                                ...schedule,
                                                horario: event.target.value,
                                            })
                                        }
                                        required
                                        type="time"
                                        value={schedule.horario}
                                    />
                                </label>
                                <FormButtons
                                    busy={busy}
                                    onCancel={() => setPanel(null)}
                                />
                            </form>
                        )}
                        {panel === 'lose' && (
                            <form
                                className="fd-form"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    updateLead({
                                        status_id: statusId('Perdido'),
                                        motivo_perda: lossReason,
                                    });
                                }}
                            >
                                <label>
                                    Motivo da perda (opcional)
                                    <select
                                        onChange={(event) =>
                                            setLossReason(event.target.value)
                                        }
                                        value={lossReason}
                                    >
                                        <option value="">Sem motivo</option>
                                        {file.options.motivosPerda.map(
                                            (reason) => (
                                                <option
                                                    key={reason}
                                                    value={reason}
                                                >
                                                    {reason}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </label>
                                <FormButtons
                                    busy={busy}
                                    label="Marcar como perdida"
                                    onCancel={() => setPanel(null)}
                                />
                            </form>
                        )}
                        {panel === 'enroll' && (
                            <form className="fd-form" onSubmit={submitEnroll}>
                                <label>
                                    Turma (opcional)
                                    <select
                                        onChange={(event) =>
                                            setClassId(event.target.value)
                                        }
                                        value={classId}
                                    >
                                        <option value="">Definir depois</option>
                                        {file.classes
                                            .filter((item) => item.vagas > 0)
                                            .map((item) => (
                                                <option
                                                    key={item.id}
                                                    value={item.id}
                                                >
                                                    {item.nome} · {item.periodo}{' '}
                                                    · {item.vagas}{' '}
                                                    {item.vagas === 1
                                                        ? 'vaga'
                                                        : 'vagas'}
                                                </option>
                                            ))}
                                    </select>
                                </label>
                                <FormButtons
                                    busy={busy}
                                    label="Matricular"
                                    onCancel={() => setPanel(null)}
                                />
                            </form>
                        )}

                        <div className="fd-body">
                            <div className="fd-timeline">
                                <h3>Linha do tempo</h3>
                                {file.timeline.length === 0 && (
                                    <p className="fd-empty">
                                        Nada registrado ainda.
                                    </p>
                                )}
                                <ol>
                                    {file.timeline.map((item, index) => (
                                        <li
                                            className={`fd-item fd-${item.tipo}`}
                                            key={`${item.em}-${index}`}
                                        >
                                            <span className="fd-when">
                                                {whenLabel(item.em)}
                                                {item.autor &&
                                                    ` · ${item.autor}`}
                                            </span>
                                            <b>{item.titulo}</b>
                                            {item.texto && (
                                                <span>{item.texto}</span>
                                            )}
                                        </li>
                                    ))}
                                </ol>
                            </div>

                            <aside className="fd-side">
                                {panel === 'edit' ? (
                                    <form
                                        className="fd-edit"
                                        onSubmit={submitEdit}
                                    >
                                        <h3>Editar dados</h3>
                                        {(
                                            [
                                                [
                                                    'responsavel',
                                                    'Responsável',
                                                    'text',
                                                ],
                                                ['telefone', 'Telefone', 'tel'],
                                                [
                                                    'telefone_secundario',
                                                    'Telefone 2',
                                                    'tel',
                                                ],
                                                ['email', 'E-mail', 'email'],
                                                ['aluno', 'Aluno', 'text'],
                                                [
                                                    'retorno_data',
                                                    'Data de retorno',
                                                    'date',
                                                ],
                                            ] as const
                                        ).map(([key, label, type]) => (
                                            <label key={key}>
                                                {label}
                                                <input
                                                    onChange={(event) =>
                                                        setEdit({
                                                            ...edit,
                                                            [key]: event.target
                                                                .value,
                                                        })
                                                    }
                                                    required={
                                                        key === 'responsavel'
                                                    }
                                                    type={type}
                                                    value={edit[key] ?? ''}
                                                />
                                            </label>
                                        ))}
                                        <label>
                                            Série
                                            <select
                                                onChange={(event) =>
                                                    setEdit({
                                                        ...edit,
                                                        serie_id:
                                                            event.target.value,
                                                    })
                                                }
                                                value={edit.serie_id ?? ''}
                                            >
                                                <option value="">—</option>
                                                {file.options.series.map(
                                                    (item) => (
                                                        <option
                                                            key={item.id}
                                                            value={item.id}
                                                        >
                                                            {item.nome}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </label>
                                        <label>
                                            Turno
                                            <select
                                                onChange={(event) =>
                                                    setEdit({
                                                        ...edit,
                                                        turno_id:
                                                            event.target.value,
                                                    })
                                                }
                                                value={edit.turno_id ?? ''}
                                            >
                                                <option value="">—</option>
                                                {file.options.shifts.map(
                                                    (item) => (
                                                        <option
                                                            key={item.id}
                                                            value={item.id}
                                                        >
                                                            {item.nome}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        </label>
                                        <label>
                                            Observações
                                            <textarea
                                                onChange={(event) =>
                                                    setEdit({
                                                        ...edit,
                                                        observacoes:
                                                            event.target.value,
                                                    })
                                                }
                                                rows={3}
                                                value={edit.observacoes ?? ''}
                                            />
                                        </label>
                                        <FormButtons
                                            busy={busy}
                                            onCancel={() => {
                                                setEdit(file.form);
                                                setPanel(null);
                                            }}
                                        />
                                    </form>
                                ) : (
                                    <dl>
                                        <div>
                                            <dt>Telefone</dt>
                                            <dd>
                                                <PhoneCell
                                                    value={file.lead.telefone}
                                                />
                                            </dd>
                                        </div>
                                        <div>
                                            <dt>Telefone 2</dt>
                                            <dd>
                                                <PhoneCell
                                                    value={
                                                        file.lead
                                                            .telefone_secundario
                                                    }
                                                />
                                            </dd>
                                        </div>
                                        <Item
                                            label="E-mail"
                                            value={file.lead.email}
                                        />
                                        <Item
                                            label="Interesse"
                                            value={[
                                                file.lead.serie,
                                                file.lead.ciclo,
                                                file.lead.turno,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        />
                                        <Item
                                            label="Origem"
                                            value={[
                                                file.lead.origem,
                                                file.lead.canal_mkt,
                                                file.lead.canal_contato,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        />
                                        <Item
                                            label="Entrada"
                                            value={dateLabel(file.lead.data)}
                                        />
                                        <Item
                                            label="Situação"
                                            value={file.lead.status}
                                            sheet={sheetSync}
                                        />
                                        <Item
                                            label="Próximo retorno"
                                            value={dateLabel(
                                                file.lead.retorno_data,
                                            )}
                                        />
                                        {file.openAppointment && (
                                            <Item
                                                label="Visita marcada"
                                                sheet={sheetSync}
                                                value={`${dateLabel(file.openAppointment.data)} ${file.openAppointment.horario ?? ''}`}
                                            />
                                        )}
                                        {file.lead.data_matricula && (
                                            <Item
                                                label="Data de matrícula"
                                                sheet={sheetSync}
                                                value={dateLabel(
                                                    file.lead.data_matricula,
                                                )}
                                            />
                                        )}
                                        <Item
                                            label="Observações"
                                            value={file.lead.observacoes}
                                        />
                                    </dl>
                                )}
                                <div className="fd-classes">
                                    <h3>Vagas na unidade</h3>
                                    {file.classes.length === 0 && (
                                        <p className="fd-empty">
                                            Nenhuma turma cadastrada.
                                        </p>
                                    )}
                                    <ul>
                                        {file.classes
                                            .slice(0, 8)
                                            .map((item) => (
                                                <li
                                                    className={
                                                        item.da_serie
                                                            ? 'match'
                                                            : ''
                                                    }
                                                    key={item.id}
                                                >
                                                    <span>
                                                        {item.nome} ·{' '}
                                                        {item.periodo}
                                                    </span>
                                                    <b>
                                                        {item.vagas}{' '}
                                                        {item.vagas === 1
                                                            ? 'vaga'
                                                            : 'vagas'}
                                                    </b>
                                                </li>
                                            ))}
                                    </ul>
                                </div>
                            </aside>
                        </div>
                    </>
                )}
            </section>
        </div>
    );
}

function Item({
    label,
    value,
    sheet = false,
}: {
    label: string;
    value: string | null;
    sheet?: boolean;
}) {
    return (
        <div>
            <dt>
                {label}
                {sheet && <SheetBadge />}
            </dt>
            <dd>{value || '—'}</dd>
        </div>
    );
}

function FormButtons({
    busy,
    onCancel,
    label = 'Salvar',
}: {
    busy: boolean;
    onCancel: () => void;
    label?: string;
}) {
    return (
        <div className="fd-form-actions">
            <button
                className="btn btn-secondary"
                onClick={onCancel}
                type="button"
            >
                Cancelar
            </button>
            <button className="btn btn-primary" disabled={busy} type="submit">
                {busy ? 'Salvando…' : label}
            </button>
        </div>
    );
}

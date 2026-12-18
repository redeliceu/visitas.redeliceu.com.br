import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import ListFilters from '@/components/visitas/ListFilters';
import type { FilterableRecord } from '@/components/visitas/ListFilters';
import DateCell from '@/components/visitas/DateCell';
import PhoneCell from '@/components/visitas/PhoneCell';
import FamilyDrawer from '@/components/visitas/FamilyDrawer';
import RecordModal, { Field } from '@/components/visitas/RecordModal';
import { SheetNotice, useSheetSync } from '@/components/visitas/SheetSync';
import StatusPill from '@/components/visitas/StatusPill';
import VisitLayout from '@/components/visitas/VisitLayout';
import { daysFromToday, isThisWeek } from '@/lib/dates';
import type { Auth } from '@/types/auth';

type Unit = { id: number; nome: string };
type Seller = { id: number; unidade_id: number; nome: string };
type Appointment = FilterableRecord & {
    status: string | null;
    unidade_id: number;
    unidade?: { id: number; nome: string } | null;
    vendedor?: { id: number; nome: string } | null;
    lead_id: number | null;
    visita_id: number | null;
    horario: string;
    observacoes: string | null;
};
type AppointmentData = {
    unidade_id: string;
    vendedor_id: string;
    data: string;
    horario: string;
    responsavel: string;
    telefone: string;
    aluno: string;
    observacoes: string;
    status: string;
};
type AppointmentView = 'hoje' | 'semana' | 'vencidos' | 'todos';
type Props = {
    auth: Auth;
    appointments: Appointment[];
    units: Unit[];
    selectedUnitId: number | null;
    sellers: Seller[];
    statuses: string[];
};

function localToday(): string {
    const date = new Date();
    const offset = date.getTimezoneOffset();

    return new Date(date.getTime() - offset * 60_000)
        .toISOString()
        .slice(0, 10);
}

function emptyAppointment(
    unitId: number | null,
    units: Unit[],
): AppointmentData {
    return {
        unidade_id: String(unitId ?? units[0]?.id ?? ''),
        vendedor_id: '',
        data: localToday(),
        horario: '',
        responsavel: '',
        telefone: '',
        aluno: '',
        observacoes: '',
        status: 'Agendado',
    };
}

export default function Appointments({
    auth,
    appointments,
    units,
    selectedUnitId,
    sellers,
    statuses,
}: Props) {
    const [editing, setEditing] = useState<Appointment | null>(null);
    const [modalOpen, setModalOpen] = useState(false);
    // Fase 2: ficha da família aberta pela linha.
    const [fichaLeadId, setFichaLeadId] = useState<number | null>(null);
    const isSeller = auth.user?.role === 'atendimento';
    const form = useForm<AppointmentData>(
        emptyAppointment(selectedUnitId, units),
    );
    // D-064: excluir é só de gestor e master.
    const canDelete = auth.user?.role !== 'atendimento';
    const sheetSync = useSheetSync(form.data.unidade_id);
    // Ordem para o dia a dia: a semana (seg a dom) em ordem; vencidos à parte.
    const [view, setView] = useState<AppointmentView>('semana');
    // Fase 5: no celular a lista abre na agenda do dia (depois de montar,
    // para não divergir do HTML do servidor).
    useEffect(() => {
        if (window.matchMedia?.('(max-width: 700px)').matches) {
            setView('hoje');
        }
    }, []);
    const views = useMemo(() => {
        const byWhen = (a: Appointment, b: Appointment) =>
            `${a.data ?? ''} ${a.horario ?? ''}`.localeCompare(
                `${b.data ?? ''} ${b.horario ?? ''}`,
            );
        const today = appointments
            .filter((item) => daysFromToday(item.data) === 0)
            .sort(byWhen);
        const week = appointments
            .filter((item) => isThisWeek(item.data))
            .sort(byWhen);
        const overdue = appointments
            .filter(
                (item) =>
                    item.status === 'Agendado' &&
                    (daysFromToday(item.data) ?? 0) < 0,
            )
            .sort((a, b) => byWhen(b, a));

        return {
            hoje: today,
            semana: week,
            vencidos: overdue,
            todos: appointments,
        };
    }, [appointments]);

    // Para o vendedor, a linha abre a ficha da família (Fase 2).
    function openRow(appointment: Appointment) {
        if (isSeller && appointment.lead_id !== null) {
            setFichaLeadId(appointment.lead_id);

            return;
        }

        openAppointment(appointment);
    }

    function openAppointment(appointment: Appointment | null = null) {
        setEditing(appointment);
        setModalOpen(true);
        form.clearErrors();
        form.setData(
            appointment
                ? {
                      unidade_id: String(appointment.unidade_id),
                      vendedor_id: appointment.vendedor_id
                          ? String(appointment.vendedor_id)
                          : '',
                      data: appointment.data?.slice(0, 10) ?? '',
                      horario: appointment.horario?.slice(0, 5) ?? '',
                      responsavel: appointment.responsavel ?? '',
                      telefone: appointment.telefone ?? '',
                      aluno: appointment.aluno ?? '',
                      observacoes: appointment.observacoes ?? '',
                      status: appointment.status ?? 'Agendado',
                  }
                : emptyAppointment(selectedUnitId, units),
        );
    }

    function closeModal() {
        setModalOpen(false);
        setEditing(null);
        form.reset();
        form.clearErrors();
    }

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { onSuccess: closeModal };

        if (editing) {
            form.put(`/agendamentos/${editing.id}`, options);
        } else {
            form.post('/agendamentos', options);
        }
    }

    function removeAppointment(appointment: Appointment) {
        if (
            appointment.visita_id !== null ||
            !window.confirm('Deseja excluir este agendamento?')
        ) {
            return;
        }

        router.delete(`/agendamentos/${appointment.id}`, {
            preserveScroll: true,
        });
    }

    function convertAppointment(appointment: Appointment) {
        if (
            !window.confirm(
                `Registrar o comparecimento de ${appointment.responsavel} e transformar este agendamento em visita?`,
            )
        ) {
            return;
        }

        router.post(
            `/agendamentos/${appointment.id}/convert`,
            {},
            { preserveScroll: true },
        );
    }

    return (
        <VisitLayout
            active="agendamentos"
            auth={auth}
            selectedUnitId={selectedUnitId}
            title="Agendamentos"
            units={units}
        >
            <div className="es-header">
                <div>
                    <h1>Agendamentos</h1>
                    <div className="es-sub">
                        Registro manual nesta etapa • preparado para central
                        futura
                    </div>
                </div>
                <button
                    className="btn btn-primary"
                    onClick={() => openAppointment()}
                    type="button"
                >
                    + Agendamento
                </button>
            </div>
            <div
                aria-label="Quais agendamentos mostrar"
                className="view-chips"
                role="group"
            >
                {(
                    [
                        ['hoje', 'Hoje'],
                        ['semana', 'Essa semana'],
                        ['vencidos', 'Vencidos'],
                        ['todos', 'Todos'],
                    ] as const
                ).map(([key, label]) => (
                    <button
                        aria-pressed={view === key}
                        className={`view-chip${key === 'vencidos' && views.vencidos.length > 0 ? ' warn' : ''}`}
                        key={key}
                        onClick={() => setView(key)}
                        type="button"
                    >
                        {label} <b>{views[key].length}</b>
                    </button>
                ))}
            </div>
            <ListFilters
                key={view}
                page="agendamentos"
                rows={views[view]}
                sellers={sellers}
                statuses={statuses}
            >
                {(filteredAppointments) => (
                    <div id="agendamentos-results">
                        <div className="es-panel es-table-wrap">
                            <table className="es-table es-table-cards">
                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th>Horário</th>
                                        {selectedUnitId === null &&
                                            units.length > 1 && (
                                                <th>Unidade</th>
                                            )}
                                        <th>Responsável</th>
                                        <th>Aluno</th>
                                        <th>Telefone</th>
                                        {!isSeller && <th>Vendedor</th>}
                                        <th>Status</th>
                                        <th>Ações</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filteredAppointments.map((appointment) => (
                                        <tr
                                            aria-label={`${isSeller && appointment.lead_id !== null ? 'Abrir ficha' : 'Editar agendamento'} de ${appointment.responsavel ?? ''}`}
                                            key={appointment.id}
                                            onClick={(event) => {
                                                const target = event.target;
                                                if (
                                                    target instanceof Element &&
                                                    target.closest(
                                                        'button, a, input, select, textarea',
                                                    )
                                                ) {
                                                    return;
                                                }

                                                openRow(appointment);
                                            }}
                                            onKeyDown={(event) => {
                                                if (
                                                    event.target ===
                                                        event.currentTarget &&
                                                    (event.key === 'Enter' ||
                                                        event.key === ' ')
                                                ) {
                                                    event.preventDefault();
                                                    openRow(appointment);
                                                }
                                            }}
                                            tabIndex={0}
                                        >
                                            <td data-label="Data">
                                                <DateCell
                                                    overdue={
                                                        appointment.status ===
                                                        'Agendado'
                                                    }
                                                    value={appointment.data}
                                                />
                                            </td>
                                            <td data-label="Horário">
                                                {appointment.horario?.slice(
                                                    0,
                                                    5,
                                                ) || '—'}
                                            </td>
                                            {selectedUnitId === null &&
                                                units.length > 1 && (
                                                    <td data-label="Unidade">
                                                        {appointment.unidade
                                                            ?.nome ?? '—'}
                                                    </td>
                                                )}
                                            <td className="card-title">
                                                <strong>
                                                    {appointment.responsavel ||
                                                        '—'}
                                                </strong>
                                            </td>
                                            <td data-label="Aluno">
                                                {appointment.aluno || '—'}
                                            </td>
                                            <td data-label="Telefone">
                                                <PhoneCell
                                                    value={appointment.telefone}
                                                />
                                            </td>
                                            {!isSeller && (
                                                <td data-label="Vendedor">
                                                    {appointment.vendedor
                                                        ?.nome ?? '—'}
                                                </td>
                                            )}
                                            <td data-label="Status">
                                                <StatusPill
                                                    status={appointment.status}
                                                />
                                            </td>
                                            <td className="card-actions">
                                                {appointment.status ===
                                                    'Agendado' &&
                                                    appointment.visita_id ===
                                                        null && (
                                                        <button
                                                            className="btn btn-primary es-row-primary"
                                                            onClick={() =>
                                                                convertAppointment(
                                                                    appointment,
                                                                )
                                                            }
                                                            title="Registrar visita (a família compareceu)"
                                                            type="button"
                                                        >
                                                            <i
                                                                className="fas fa-arrow-right-to-bracket"
                                                                aria-hidden="true"
                                                            />{' '}
                                                            Registrar visita
                                                        </button>
                                                    )}{' '}
                                                {appointment.lead_id !==
                                                    null && (
                                                    <button
                                                        aria-label="Abrir ficha da família"
                                                        className="btn btn-secondary es-icon-action"
                                                        onClick={() =>
                                                            setFichaLeadId(
                                                                appointment.lead_id,
                                                            )
                                                        }
                                                        title="Abrir ficha da família"
                                                        type="button"
                                                    >
                                                        <i
                                                            className="fas fa-address-card"
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                )}{' '}
                                                <button
                                                    aria-label="Editar agendamento"
                                                    className="btn btn-secondary es-icon-action"
                                                    onClick={() =>
                                                        openAppointment(
                                                            appointment,
                                                        )
                                                    }
                                                    title="Editar agendamento"
                                                    type="button"
                                                >
                                                    <i
                                                        className="fas fa-pen"
                                                        aria-hidden="true"
                                                    />
                                                </button>{' '}
                                                {canDelete && (
                                                    <button
                                                        aria-label="Excluir agendamento"
                                                        className="btn btn-delete es-icon-action"
                                                        disabled={
                                                            appointment.visita_id !==
                                                            null
                                                        }
                                                        onClick={() =>
                                                            removeAppointment(
                                                                appointment,
                                                            )
                                                        }
                                                        title={
                                                            appointment.visita_id !==
                                                            null
                                                                ? 'Agendamento vinculado a uma visita'
                                                                : 'Excluir agendamento'
                                                        }
                                                        type="button"
                                                    >
                                                        <i
                                                            className="fas fa-trash"
                                                            aria-hidden="true"
                                                        />
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {filteredAppointments.length === 0 && (
                                        <tr>
                                            <td
                                                className="es-empty"
                                                colSpan={
                                                    selectedUnitId === null &&
                                                    units.length > 1
                                                        ? 9
                                                        : 8
                                                }
                                            >
                                                Nenhum registro encontrado para
                                                os filtros selecionados.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </ListFilters>
            {modalOpen && (
                <RecordModal
                    onClose={closeModal}
                    onSubmit={submit}
                    processing={form.processing}
                    title={editing ? 'Editar agendamento' : 'Novo agendamento'}
                >
                    {sheetSync && <SheetNotice />}
                    <Field error={form.errors.unidade_id} label="Unidade">
                        <select
                            disabled={editing?.lead_id != null}
                            onChange={(event) =>
                                form.setData('unidade_id', event.target.value)
                            }
                            value={form.data.unidade_id}
                        >
                            {units.map((unit) => (
                                <option key={unit.id} value={unit.id}>
                                    {unit.nome}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field
                        error={form.errors.vendedor_id}
                        fromSheet={sheetSync}
                        label="Vendedor"
                    >
                        <select
                            onChange={(event) =>
                                form.setData('vendedor_id', event.target.value)
                            }
                            value={form.data.vendedor_id}
                        >
                            <option value="">Não atribuído</option>
                            {sellers
                                .filter(
                                    (seller) =>
                                        String(seller.unidade_id) ===
                                        form.data.unidade_id,
                                )
                                .map((seller) => (
                                    <option key={seller.id} value={seller.id}>
                                        {seller.nome}
                                    </option>
                                ))}
                        </select>
                    </Field>
                    <Field
                        error={form.errors.data}
                        fromSheet={sheetSync}
                        label="Data"
                    >
                        <input
                            onChange={(event) =>
                                form.setData('data', event.target.value)
                            }
                            required
                            type="date"
                            value={form.data.data}
                        />
                    </Field>
                    <Field
                        error={form.errors.horario}
                        fromSheet={sheetSync}
                        label="Horário"
                    >
                        <input
                            onChange={(event) =>
                                form.setData('horario', event.target.value)
                            }
                            required
                            type="time"
                            value={form.data.horario}
                        />
                    </Field>
                    <Field
                        error={form.errors.responsavel}
                        label="Responsável *"
                    >
                        <input
                            onChange={(event) =>
                                form.setData('responsavel', event.target.value)
                            }
                            required
                            value={form.data.responsavel}
                        />
                    </Field>
                    <Field error={form.errors.aluno} label="Aluno">
                        <input
                            onChange={(event) =>
                                form.setData('aluno', event.target.value)
                            }
                            value={form.data.aluno}
                        />
                    </Field>
                    <Field error={form.errors.telefone} label="Telefone">
                        <input
                            onChange={(event) =>
                                form.setData('telefone', event.target.value)
                            }
                            value={form.data.telefone}
                        />
                    </Field>
                    <Field
                        error={form.errors.status}
                        fromSheet={sheetSync}
                        label="Status"
                    >
                        <select
                            onChange={(event) =>
                                form.setData('status', event.target.value)
                            }
                            value={form.data.status}
                        >
                            {statuses.map((status) => (
                                <option key={status} value={status}>
                                    {status}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Field error={form.errors.observacoes} label="Observações">
                        <textarea
                            onChange={(event) =>
                                form.setData('observacoes', event.target.value)
                            }
                            value={form.data.observacoes}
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

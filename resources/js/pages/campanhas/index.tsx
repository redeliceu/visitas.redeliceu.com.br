import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import RecordModal, { Field } from '@/components/visitas/RecordModal';
import VisitLayout from '@/components/visitas/VisitLayout';
import type { Auth } from '@/types/auth';

type SellerGoal = {
    id: number;
    nome: string;
    meta: number | null;
    sales: number | null;
    progresso: number | null;
};
type Campaign = {
    id: number;
    unidade_id: number;
    inicio: string | null;
    fim: string | null;
    meta: number | null;
    progresso: number | null;
};
type ConversionGoals = {
    appointments: number | null;
    visits: number | null;
    sales: number | null;
};
type CampaignUnit = {
    id: number;
    nome: string;
    campaign: Campaign | null;
    sellers: SellerGoal[];
    conversion_goals: ConversionGoals | null;
    summary: {
        leads: number;
        appointments: number;
        visits: number;
        sales: number | null;
        rematriculas: number | null;
    };
};
type Unit = { id: number; nome: string };
type Props = {
    auth: Auth;
    units: CampaignUnit[];
    availableUnits: Unit[];
    selectedUnitId: number | null;
};
/** O que cada perfil enxerga e pode fazer (D-048, D-049). */
type Access = {
    canManage: boolean;
    showNumbers: boolean;
    sellerView: boolean;
};

const CONVERSION_FIELDS: Array<[keyof ConversionGoals, string]> = [
    ['appointments', 'Lead → agendamento'],
    ['visits', 'Agendamento → visita'],
    ['sales', 'Visita → matrícula'],
];

const brDate = (value: string) => value.split('-').reverse().join('/');
const number = (value: number) => value.toLocaleString('pt-BR');
const percentage = (value: number) =>
    `${value.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`;

/** Situação da campanha pela data de hoje. */
function period(campaign: Campaign) {
    const now = new Date();
    const today = [
        now.getFullYear(),
        String(now.getMonth() + 1).padStart(2, '0'),
        String(now.getDate()).padStart(2, '0'),
    ].join('-');

    if (campaign.inicio && today < campaign.inicio) {
        return { tone: 'soon', label: 'Ainda não começou' };
    }

    if (campaign.fim && today > campaign.fim) {
        return { tone: 'closed', label: 'Encerrada' };
    }

    return { tone: 'running', label: 'Em andamento' };
}

function ProgressBar({ value, label }: { value: number; label: string }) {
    return (
        <div aria-label={label} className="mt-bar" role="img">
            <span style={{ width: `${Math.min(100, value)}%` }} />
        </div>
    );
}

function CampaignModal({
    unit,
    onClose,
}: {
    unit: CampaignUnit;
    onClose: () => void;
}) {
    const form = useForm({
        unidade_id: String(unit.id),
        inicio: unit.campaign?.inicio ?? '',
        fim: unit.campaign?.fim ?? '',
        meta: String(unit.campaign?.meta ?? 100),
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };

        if (unit.campaign) {
            form.put(`/campanhas/${unit.campaign.id}`, options);
        } else {
            form.post('/campanhas', options);
        }
    }

    return (
        <RecordModal
            onClose={onClose}
            onSubmit={submit}
            processing={form.processing}
            submitLabel="Salvar campanha"
            title={`${unit.campaign ? 'Editar' : 'Definir'} campanha: ${unit.nome}`}
        >
            <Field error={form.errors.inicio} label="Início">
                <input
                    onChange={(event) =>
                        form.setData('inicio', event.target.value)
                    }
                    required
                    type="date"
                    value={form.data.inicio}
                />
            </Field>
            <Field error={form.errors.fim} label="Fim">
                <input
                    onChange={(event) =>
                        form.setData('fim', event.target.value)
                    }
                    required
                    type="date"
                    value={form.data.fim}
                />
            </Field>
            <Field error={form.errors.meta} label="Meta de matrículas">
                <input
                    max="100000"
                    min="1"
                    onChange={(event) =>
                        form.setData('meta', event.target.value)
                    }
                    required
                    type="number"
                    value={form.data.meta}
                />
            </Field>
            {form.errors.unidade_id && (
                <div className="field-error" role="alert">
                    {form.errors.unidade_id}
                </div>
            )}
        </RecordModal>
    );
}

function ConversionModal({
    unit,
    onClose,
}: {
    unit: CampaignUnit;
    onClose: () => void;
}) {
    const goals = unit.conversion_goals;
    const form = useForm({
        appointments: String(goals?.appointments ?? ''),
        visits: String(goals?.visits ?? ''),
        sales: String(goals?.sales ?? ''),
        todas: false,
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.put(`/campanhas/conversao/${unit.id}`, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <RecordModal
            onClose={onClose}
            onSubmit={submit}
            processing={form.processing}
            title={`Metas de conversão: ${unit.nome}`}
        >
            {CONVERSION_FIELDS.map(([key, label]) => (
                <Field
                    error={form.errors[key]}
                    key={key}
                    label={`${label} (%)`}
                >
                    <input
                        max="100"
                        min="0.1"
                        onChange={(event) =>
                            form.setData(key, event.target.value)
                        }
                        placeholder="Sem meta"
                        step="0.1"
                        type="number"
                        value={form.data[key]}
                    />
                </Field>
            ))}
            <label className="mp-check">
                <input
                    checked={form.data.todas}
                    onChange={(event) =>
                        form.setData('todas', event.target.checked)
                    }
                    type="checkbox"
                />
                Usar estes valores em todas as unidades
            </label>
        </RecordModal>
    );
}

/** Uma linha da equipe; o master edita a meta ali mesmo. */
function SellerRow({
    campaign,
    seller,
    access,
}: {
    campaign: Campaign;
    seller: SellerGoal;
    access: Access;
}) {
    const form = useForm({
        vendedor_id: String(seller.id),
        meta: String(seller.meta ?? ''),
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post(`/campanhas/${campaign.id}/metas`, {
            preserveScroll: true,
        });
    }

    return (
        <li>
            <strong>{seller.nome}</strong>
            {access.showNumbers && (
                <span className="mt-done">
                    {number(seller.sales ?? 0)}
                    <small> matrículas</small>
                </span>
            )}
            {access.canManage ? (
                <form className="mt-seller-goal" onSubmit={submit}>
                    <input
                        aria-label={`Meta de ${seller.nome}`}
                        max="100000"
                        min="0"
                        onChange={(event) =>
                            form.setData('meta', event.target.value)
                        }
                        placeholder="Meta"
                        required
                        type="number"
                        value={form.data.meta}
                    />
                    {form.isDirty && (
                        <button disabled={form.processing} type="submit">
                            Salvar
                        </button>
                    )}
                    {form.errors.meta && (
                        <span className="field-error">{form.errors.meta}</span>
                    )}
                </form>
            ) : (
                access.showNumbers && (
                    <span className="mt-seller-goal">
                        {seller.meta ? `meta ${number(seller.meta)}` : '—'}
                    </span>
                )
            )}
            <div className="mt-seller-progress">
                {seller.progresso === null ? (
                    <small>Sem meta</small>
                ) : (
                    <>
                        <ProgressBar
                            label={`${seller.nome}: ${seller.progresso}% da meta`}
                            value={seller.progresso}
                        />
                        <b>{seller.progresso}%</b>
                    </>
                )}
            </div>
        </li>
    );
}

function CampaignProgress({
    unit,
    campaign,
    access,
}: {
    unit: CampaignUnit;
    campaign: Campaign;
    access: Access;
}) {
    const sales = unit.summary.sales ?? 0;
    const meta = campaign.meta ?? 0;
    const progress =
        access.showNumbers && meta > 0
            ? Math.min(100, (sales / meta) * 100)
            : (campaign.progresso ?? 0);
    const hasGoal = access.showNumbers ? meta > 0 : campaign.progresso !== null;
    const stats: Array<[string, number, string?]> = [
        ['Leads', unit.summary.leads],
        ['Agendamentos', unit.summary.appointments],
        ['Visitas', unit.summary.visits],
    ];

    if (access.showNumbers) {
        stats.push(['Matrículas', sales, 'is-new']);

        if (unit.summary.rematriculas !== null) {
            stats.push([
                'Rematrículas',
                unit.summary.rematriculas,
                'is-renewal',
            ]);
        }
    }

    return (
        <>
            <div className="mt-progress">
                <div className="mt-progress-value">
                    <small>
                        {access.sellerView
                            ? 'Minha meta atingida'
                            : 'Meta atingida'}
                    </small>
                    <strong>{hasGoal ? percentage(progress) : '—'}</strong>
                </div>
                <div className="mt-progress-detail">
                    <ProgressBar
                        label={
                            hasGoal
                                ? `Meta atingida: ${percentage(progress)}`
                                : 'Meta não definida'
                        }
                        value={progress}
                    />
                    <p>
                        {!hasGoal ? (
                            'Meta não definida.'
                        ) : access.showNumbers ? (
                            <>
                                <b>{number(sales)}</b> de <b>{number(meta)}</b>{' '}
                                matrículas ·{' '}
                                {sales >= meta
                                    ? 'meta batida'
                                    : `faltam ${number(meta - sales)}`}
                            </>
                        ) : (
                            'Percentual da campanha até hoje.'
                        )}
                    </p>
                </div>
            </div>
            <dl
                aria-label={
                    access.sellerView
                        ? 'Meu funil na campanha'
                        : 'Funil da campanha'
                }
                className="mt-stats"
            >
                {stats.map(([label, value, tone]) => (
                    <div className={tone} key={label}>
                        <dt>{label}</dt>
                        <dd>{number(value)}</dd>
                    </div>
                ))}
            </dl>
        </>
    );
}

function UnitCard({
    unit,
    access,
    startOpen,
}: {
    unit: CampaignUnit;
    access: Access;
    startOpen: boolean;
}) {
    const [editing, setEditing] = useState<'campaign' | 'conversion' | null>(
        null,
    );
    const campaign = unit.campaign;
    const status = campaign ? period(campaign) : null;
    const close = () => setEditing(null);

    return (
        <section aria-label={unit.nome} className="mt-card">
            <header>
                <div>
                    <h2>{unit.nome}</h2>
                    <p>
                        {campaign?.inicio && campaign.fim
                            ? `Campanha de ${brDate(campaign.inicio)} a ${brDate(campaign.fim)}`
                            : 'Sem campanha configurada'}
                    </p>
                </div>
                {status && (
                    <span className={`mt-chip is-${status.tone}`}>
                        {status.label}
                    </span>
                )}
                {access.canManage && (
                    <button
                        className={`btn ${campaign ? 'btn-secondary' : 'btn-primary'}`}
                        onClick={() => setEditing('campaign')}
                        type="button"
                    >
                        <i
                            aria-hidden="true"
                            className={`fas ${campaign ? 'fa-pen' : 'fa-plus'}`}
                        />{' '}
                        {campaign ? 'Editar campanha' : 'Definir campanha'}
                    </button>
                )}
            </header>

            {campaign && (
                <>
                    <CampaignProgress
                        access={access}
                        campaign={campaign}
                        unit={unit}
                    />
                    <details className="mt-team" open={startOpen}>
                        <summary>
                            {access.sellerView
                                ? 'Minha meta individual'
                                : 'Metas individuais'}
                            <span>{unit.sellers.length}</span>
                        </summary>
                        {unit.sellers.length > 0 ? (
                            <>
                                <ul>
                                    {unit.sellers.map((seller) => (
                                        // A chave refaz o formulário depois de salvar.
                                        <SellerRow
                                            access={access}
                                            campaign={campaign}
                                            key={`${seller.id}-${seller.meta}`}
                                            seller={seller}
                                        />
                                    ))}
                                </ul>
                                {unit.summary.rematriculas !== null && (
                                    <p className="mt-hint">
                                        O Sponte não informa o vendedor: por
                                        pessoa, valem as matrículas registradas
                                        no sistema.
                                    </p>
                                )}
                            </>
                        ) : (
                            <p className="mt-hint">
                                Não há vendedores ativos vinculados a esta
                                unidade.
                            </p>
                        )}
                    </details>
                </>
            )}

            {access.canManage && (
                <footer>
                    <span className="mt-footer-title">Metas de conversão</span>
                    {CONVERSION_FIELDS.map(([key, label]) => {
                        const goal = unit.conversion_goals?.[key] ?? null;

                        return (
                            <span className="mt-conversion" key={key}>
                                {label}{' '}
                                <b>{goal === null ? '—' : percentage(goal)}</b>
                            </span>
                        );
                    })}
                    <button
                        className="mt-link"
                        onClick={() => setEditing('conversion')}
                        type="button"
                    >
                        Editar
                    </button>
                </footer>
            )}

            {editing === 'campaign' && (
                <CampaignModal onClose={close} unit={unit} />
            )}
            {editing === 'conversion' && (
                <ConversionModal onClose={close} unit={unit} />
            )}
        </section>
    );
}

export default function Campaigns({
    auth,
    units,
    availableUnits,
    selectedUnitId,
}: Props) {
    // Só o master define metas; o gestor vê os números das próprias unidades e
    // o vendedor, apenas percentuais (D-048, D-049).
    const canManage = auth.user?.role === 'master';
    const access: Access = {
        canManage,
        showNumbers: canManage || auth.user?.role === 'gestor',
        sellerView: auth.user?.role === 'atendimento',
    };

    return (
        <VisitLayout
            active="campanhas"
            auth={auth}
            selectedUnitId={selectedUnitId}
            title="Metas"
            units={availableUnits}
        >
            <div className="es-header">
                <div>
                    <h1>Metas e Campanhas</h1>
                    <div className="es-sub">
                        Andamento da campanha, da equipe e metas de cada unidade
                    </div>
                </div>
            </div>

            <div className="mt-list">
                {units.map((unit) => (
                    <UnitCard
                        access={access}
                        key={unit.id}
                        // Com várias unidades, a equipe começa recolhida.
                        startOpen={units.length === 1}
                        unit={unit}
                    />
                ))}
            </div>
            {units.length === 0 && (
                <div className="es-empty">
                    Nenhuma unidade disponível para configurar metas.
                </div>
            )}
        </VisitLayout>
    );
}

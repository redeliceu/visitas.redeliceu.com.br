import { Head, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import type { Auth } from '@/types/auth';

type Unit = { id: number; nome: string };
type Props = {
    title: string;
    active:
        | 'leads'
        | 'agendamentos'
        | 'visitas'
        | 'home'
        | 'turmas'
        | 'campanhas'
        | 'desafios'
        | 'relatorios'
        | 'planilha-pendencias'
        | 'conferencia-matriculas'
        | 'vendedores'
        | 'painel-vendas'
        | 'legacy-import'
        | 'admin-users'
        | 'admin-units';
    auth: Auth;
    units: Unit[];
    selectedUnitId: number | null;
    preservedQuery?: Record<string, string>;
    /** Conteúdo ocupa toda a área (sem respiro), ex.: arena dos desafios. */
    fullBleed?: boolean;
    /** Master vendo a tela como o gestor da unidade selecionada. */
    managerView?: boolean;
    children: ReactNode;
};

const roleLabels = {
    master: 'Acesso master',
    gestor: 'Gestor de unidade',
    atendimento: 'Atendimento / Vendedor',
};

// managerOnly: telas de gestão fora do menu do vendedor (D-064).
const navigation: {
    href: string;
    icon: string;
    label: string;
    key: string;
    managerOnly?: boolean;
}[] = [
    { href: '/', icon: 'fa-chart-line', label: 'Dashboard', key: 'home' },
    { href: '/leads', icon: 'fa-address-card', label: 'Leads', key: 'leads' },
    {
        href: '/agendamentos',
        icon: 'fa-calendar-check',
        label: 'Agendamentos',
        key: 'agendamentos',
    },
    { href: '/visitas', icon: 'fa-school', label: 'Visitas', key: 'visitas' },
    {
        href: '/matriculas/conferencia',
        icon: 'fa-clipboard-check',
        label: 'Conferir matrículas',
        key: 'conferencia-matriculas',
    },
    {
        href: '/vendedores',
        icon: 'fa-users',
        label: 'Vendedores',
        key: 'vendedores',
        managerOnly: true,
    },
    {
        href: '/painel-vendas',
        icon: 'fa-chart-pie',
        label: 'Painel de Vendas',
        key: 'painel-vendas',
        managerOnly: true,
    },
    {
        href: '/turmas',
        icon: 'fa-table-cells-large',
        label: 'Mapa de Turmas',
        key: 'turmas',
    },
    {
        href: '/campanhas',
        icon: 'fa-bullseye',
        label: 'Metas',
        key: 'campanhas',
    },
    {
        href: '/desafios',
        icon: 'fa-rocket',
        label: 'Desafios',
        key: 'desafios',
    },
    {
        href: '/relatorios',
        icon: 'fa-file-csv',
        label: 'Relatórios',
        key: 'relatorios',
        managerOnly: true,
    },
    {
        href: '/planilha/pendencias',
        icon: 'fa-triangle-exclamation',
        label: 'Pendências da planilha',
        key: 'planilha-pendencias',
    },
];

export default function VisitLayout({
    title,
    active,
    auth,
    units,
    selectedUnitId,
    preservedQuery = {},
    fullBleed = false,
    managerView = false,
    children,
}: Props) {
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const page = usePage<{
        errors?: Record<string, string>;
        flash?: { success?: string | null; warning?: string | null };
        unitPendings?: Record<string, number> | null;
        enrollmentChecks?: number | null;
    }>();
    const user = auth.user;
    const firstError = Object.values(page.props.errors ?? {})[0];

    if (!user) {
        return null;
    }

    // Na prévia, menu e cabeçalho ficam como os do gestor.
    const role = managerView ? 'gestor' : user.role;
    const unitName = units.find((unit) => unit.id === selectedUnitId)?.nome;
    // D-061: o vendedor trabalha uma unidade por vez e vê as pendências das outras.
    const isSeller = role === 'atendimento';
    const unitPendings = page.props.unitPendings ?? {};
    // D-065: matrículas aguardando conferência no Sponte.
    const enrollmentChecks = page.props.enrollmentChecks ?? 0;
    const menu = navigation.filter((item) => !(isSeller && item.managerOnly));

    function unitLabel(unit: Unit) {
        const pending = unitPendings[String(unit.id)] ?? 0;

        if (!isSeller || unit.id === selectedUnitId || pending === 0) {
            return unit.nome;
        }

        return `${unit.nome} · ${pending} ${pending === 1 ? 'pendente' : 'pendentes'}`;
    }

    // Na prévia, o menu continua filtrado na escola.
    function menuHref(href: string) {
        if (!managerView) {
            return href;
        }

        const path = href === '/' ? '/painel-gestor' : href;
        const mode = href === '/' ? '&como=gestor' : '';

        return `${path}?unidade_id=${selectedUnitId}${mode}`;
    }

    function selectUnit(unitId: string) {
        router.get(
            window.location.pathname,
            { ...preservedQuery, ...(unitId ? { unidade_id: unitId } : {}) },
            { preserveState: false, replace: true },
        );
    }

    return (
        <>
            <Head title={title} />
            <div className="app-container">
                <aside
                    className={`sidebar${sidebarOpen ? ' open' : ''}`}
                    id="sidebar"
                >
                    <div className="sidebar-header">
                        <img
                            className="sidebar-logo"
                            src="/images/rede-liceu.png"
                            alt="Rede Liceu"
                        />
                        <p className="sidebar-subtitle">
                            Sistema de Controle de Visitas
                        </p>
                    </div>
                    <ul className="nav-menu">
                        {menu.map((item) => (
                            <li key={item.key}>
                                <a
                                    className={`nav-item${active === item.key ? ' active' : ''}`}
                                    href={menuHref(item.href)}
                                    aria-current={
                                        active === item.key ? 'page' : undefined
                                    }
                                    onClick={() => setSidebarOpen(false)}
                                >
                                    <i
                                        className={`fas ${item.icon}`}
                                        aria-hidden="true"
                                    />
                                    <span>{item.label}</span>
                                    {item.key === 'conferencia-matriculas' &&
                                        enrollmentChecks > 0 && (
                                            <b
                                                aria-label={`${enrollmentChecks} para conferir`}
                                                className="nav-badge"
                                            >
                                                {enrollmentChecks}
                                            </b>
                                        )}
                                </a>
                            </li>
                        ))}
                        {role === 'master' && (
                            <>
                                <li>
                                    <a
                                        className={`nav-item${active === 'legacy-import' ? ' active' : ''}`}
                                        href="/admin/legacy-import"
                                        aria-current={
                                            active === 'legacy-import'
                                                ? 'page'
                                                : undefined
                                        }
                                        onClick={() => setSidebarOpen(false)}
                                    >
                                        <i
                                            className="fas fa-file-import"
                                            aria-hidden="true"
                                        />
                                        <span>Importar planilha antiga</span>
                                    </a>
                                </li>
                                <li>
                                    <a
                                        className={`nav-item${active === 'admin-users' ? ' active' : ''}`}
                                        href="/admin/users"
                                        aria-current={
                                            active === 'admin-users'
                                                ? 'page'
                                                : undefined
                                        }
                                    >
                                        <i
                                            className="fas fa-users"
                                            aria-hidden="true"
                                        />
                                        <span>Usuários</span>
                                    </a>
                                </li>
                                <li>
                                    <a
                                        className={`nav-item${active === 'admin-units' ? ' active' : ''}`}
                                        href="/admin/units"
                                        aria-current={
                                            active === 'admin-units'
                                                ? 'page'
                                                : undefined
                                        }
                                    >
                                        <i
                                            className="fas fa-school"
                                            aria-hidden="true"
                                        />
                                        <span>Unidades</span>
                                    </a>
                                </li>
                            </>
                        )}
                    </ul>
                </aside>
                <button
                    aria-label="Fechar menu"
                    className={`sidebar-mobile-overlay${sidebarOpen ? ' show' : ''}`}
                    onClick={() => setSidebarOpen(false)}
                    type="button"
                />
                <main
                    className={`main-content${fullBleed ? ' is-full-bleed' : ''}`}
                >
                    <header className="topbar">
                        <button
                            aria-label="Abrir menu"
                            className="mobile-menu-btn"
                            onClick={() => setSidebarOpen(true)}
                            type="button"
                        >
                            <i className="fas fa-bars" aria-hidden="true" />
                        </button>
                        <div className="topbar-left">
                            <div className="topbar-title">{title}</div>
                            <div className="topbar-breadcrumb">
                                Início / {title}
                            </div>
                        </div>
                        <div className="topbar-right">
                            {units.length > 0 && (
                                <select
                                    id="unidade"
                                    aria-label="Selecionar unidade"
                                    onChange={(event) =>
                                        selectUnit(event.target.value)
                                    }
                                    title="Selecionar unidade"
                                    value={selectedUnitId ?? ''}
                                >
                                    {role === 'master' && (
                                        <option value="">
                                            Todas as unidades
                                        </option>
                                    )}
                                    {role === 'gestor' && units.length > 1 && (
                                        <option value="">
                                            Todas as unidades vinculadas
                                        </option>
                                    )}
                                    {units.map((unit) => (
                                        <option key={unit.id} value={unit.id}>
                                            {unitLabel(unit)}
                                        </option>
                                    ))}
                                </select>
                            )}
                            <div className="topbar-user">
                                <button
                                    aria-expanded={userMenuOpen}
                                    className="topbar-user-btn"
                                    onClick={() =>
                                        setUserMenuOpen((isOpen) => !isOpen)
                                    }
                                    type="button"
                                >
                                    <span className="topbar-avatar">
                                        {user.name.charAt(0).toUpperCase()}
                                    </span>
                                    <span className="topbar-user-copy">
                                        <span className="topbar-user-name">
                                            {user.name}
                                        </span>
                                        <span className="topbar-user-role">
                                            {roleLabels[role]}
                                        </span>
                                    </span>
                                    <i
                                        className="fas fa-chevron-down"
                                        aria-hidden="true"
                                    />
                                </button>
                                <div
                                    className={`topbar-user-menu${userMenuOpen ? ' open' : ''}`}
                                >
                                    <button
                                        onClick={() => router.get('/profile')}
                                        type="button"
                                    >
                                        <i
                                            className="fas fa-user"
                                            aria-hidden="true"
                                        />
                                        Meu perfil
                                    </button>
                                    <button
                                        className="logout-item"
                                        onClick={() => router.post('/logout')}
                                        type="button"
                                    >
                                        <i
                                            className="fas fa-right-from-bracket"
                                            aria-hidden="true"
                                        />
                                        Sair
                                    </button>
                                </div>
                            </div>
                        </div>
                    </header>
                    <div className="content">
                        {page.props.flash?.success && (
                            <div className="visit-notice" role="status">
                                {page.props.flash.success}
                            </div>
                        )}
                        {page.props.flash?.warning && (
                            <div className="visit-notice warning" role="status">
                                {page.props.flash.warning}
                            </div>
                        )}
                        {firstError && (
                            <div className="visit-notice error" role="alert">
                                {firstError}
                            </div>
                        )}
                        {managerView && (
                            <div className="visit-manager-view" role="status">
                                <p>
                                    <i
                                        aria-hidden="true"
                                        className="fas fa-eye"
                                    />
                                    <span>
                                        Visualizando como gestor de{' '}
                                        <b>{unitName}</b>. As outras telas do
                                        menu abrem com o seu acesso master,
                                        filtradas nesta escola.
                                    </span>
                                </p>
                                <button
                                    onClick={() => router.get('/')}
                                    type="button"
                                >
                                    Voltar à visão master
                                </button>
                            </div>
                        )}
                        {children}
                    </div>
                </main>
            </div>
        </>
    );
}

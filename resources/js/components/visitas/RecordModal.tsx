import type { FormEvent, ReactNode } from 'react';
import { SheetBadge } from '@/components/visitas/SheetSync';

type Props = {
    title: string;
    onClose: () => void;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
    processing: boolean;
    submitLabel?: string;
    hideActions?: boolean;
    submitDisabled?: boolean;
    className?: string;
    children: ReactNode;
};

export function Field({
    label,
    error,
    fromSheet = false,
    children,
}: {
    label: string;
    error?: string;
    /** Campo sobrescrito pela sincronização da planilha (D-060). */
    fromSheet?: boolean;
    children: ReactNode;
}) {
    return (
        <label>
            {fromSheet ? (
                <span className="field-label-row">
                    {label}
                    <SheetBadge />
                </span>
            ) : (
                label
            )}
            {children}
            {error && <span className="field-error">{error}</span>}
        </label>
    );
}

export default function RecordModal({
    title,
    onClose,
    onSubmit,
    processing,
    submitLabel = 'Salvar',
    hideActions = false,
    submitDisabled = false,
    className,
    children,
}: Props) {
    return (
        <div className="es-modal" role="presentation">
            <button
                aria-label="Fechar modal"
                className="es-modal-backdrop"
                onClick={onClose}
                tabIndex={-1}
                type="button"
            />
            <section
                aria-labelledby="modal-title"
                aria-modal="true"
                className={`es-modal-card ${className ?? ''}`.trim()}
                role="dialog"
            >
                <div className="es-modal-head">
                    <h2 id="modal-title">{title}</h2>
                    <button
                        aria-label="Fechar"
                        className="es-close"
                        onClick={onClose}
                        type="button"
                    >
                        ×
                    </button>
                </div>
                <form onSubmit={onSubmit}>
                    <div className="es-form">{children}</div>
                    {!hideActions && (
                        <div className="es-actions">
                            <button
                                className="btn btn-secondary"
                                onClick={onClose}
                                type="button"
                            >
                                Cancelar
                            </button>
                            <button
                                className="btn btn-primary"
                                disabled={processing || submitDisabled}
                                type="submit"
                            >
                                {processing ? 'Salvando...' : submitLabel}
                            </button>
                        </div>
                    )}
                </form>
            </section>
        </div>
    );
}

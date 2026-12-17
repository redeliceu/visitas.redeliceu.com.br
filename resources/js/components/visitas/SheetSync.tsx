import { usePage } from '@inertiajs/react';

/**
 * D-060: enquanto a planilha Google mandar, alguns campos são sobrescritos
 * pela sincronização. Unidades com planilha ligada vêm em `sheetUnitIds`.
 */
export function useSheetSync(unitId: number | string | null | undefined) {
    const { sheetUnitIds } = usePage<{ sheetUnitIds?: number[] }>().props;

    if (unitId === null || unitId === undefined || unitId === '') {
        return false;
    }

    return (sheetUnitIds ?? []).includes(Number(unitId));
}

export function SheetBadge() {
    return (
        <span
            className="sheet-badge"
            title="A sincronização com a planilha pode trocar este valor."
        >
            vem da planilha
        </span>
    );
}

export function SheetNotice() {
    return (
        <p className="sheet-notice" role="note">
            Esta unidade sincroniza com a planilha a cada 15 minutos. Campos
            marcados com &quot;vem da planilha&quot; voltam ao valor da planilha
            se ela tiver outro.
        </p>
    );
}

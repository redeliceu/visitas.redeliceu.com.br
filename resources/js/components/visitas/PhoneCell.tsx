/**
 * Telefone no padrão brasileiro: (11) 96802-8979 ou (11) 3064-9495.
 * Número que não parece telefone (curto, longo ou todo igual) aparece como
 * veio, com aviso, para o vendedor corrigir.
 */
export function formatPhone(value: string | null | undefined): {
    text: string;
    valid: boolean;
} {
    const raw = (value ?? '').trim();
    let digits = raw.replace(/\D/g, '');

    if (digits === '') {
        return { text: raw || '—', valid: raw === '' };
    }

    if (digits.length >= 12 && digits.startsWith('55')) {
        digits = digits.slice(2);
    }

    const repeated = /^(\d)\1+$/.test(digits);

    if (repeated || (digits.length !== 10 && digits.length !== 11)) {
        return { text: raw, valid: false };
    }

    const area = digits.slice(0, 2);
    const rest = digits.slice(2);
    const split = rest.length === 9 ? 5 : 4;

    return {
        text: `(${area}) ${rest.slice(0, split)}-${rest.slice(split)}`,
        valid: true,
    };
}

export default function PhoneCell({
    value,
}: {
    value: string | null | undefined;
}) {
    const phone = formatPhone(value);

    if (phone.valid && phone.text !== '—') {
        // Toque para ligar no celular (Fase 5); conversas seguem na SellFlux.
        return (
            <a
                className="phone-cell"
                href={`tel:+55${phone.text.replace(/\D/g, '')}`}
                title="Ligar"
            >
                {phone.text}
            </a>
        );
    }

    if (phone.valid) {
        return <span className="phone-cell">{phone.text}</span>;
    }

    return (
        <span
            className="phone-cell invalid"
            title="Este telefone parece inválido. Confira e corrija no cadastro."
        >
            {phone.text}
            <small>telefone inválido</small>
        </span>
    );
}

const number = (value: number) => value.toLocaleString('pt-BR');

type Props = {
    matriculas: number;
    rematriculas: number;
    /** Sem título é a versão curta, usada dentro do cartão de cada unidade. */
    title?: string;
    caption?: string;
    notes?: { matriculas: string; rematriculas: string };
    /** Matrículas novas pela planilha do colégio, só para conferir com o Sponte. */
    planilha?: number;
};

/** Matrículas novas e rematrículas do Sponte, lado a lado e com o mesmo peso (D-053). */
export default function EnrollmentHighlight({
    matriculas,
    rematriculas,
    title,
    caption,
    notes,
    planilha,
}: Props) {
    const total = matriculas + rematriculas;
    const items = [
        {
            key: 'new',
            label: 'Matrículas novas',
            icon: 'fa-user-plus',
            value: matriculas,
            note: notes?.matriculas,
            sheet: planilha,
        },
        {
            key: 'renewal',
            label: 'Rematrículas',
            icon: 'fa-rotate',
            value: rematriculas,
            note: notes?.rematriculas,
        },
    ];

    return (
        <section
            aria-label={title ?? 'Matrículas e rematrículas'}
            className={`rm-highlight${title ? '' : ' is-compact'}`}
        >
            {title && (
                <header>
                    <h2>{title}</h2>
                    <span>
                        {caption ? `${caption} · ` : ''}
                        {number(total)} no total
                    </span>
                </header>
            )}
            <dl>
                {items.map((item) => (
                    <div className={`is-${item.key}`} key={item.key}>
                        <dt>
                            <i
                                aria-hidden="true"
                                className={`fas ${item.icon}`}
                            />
                            {item.label}
                        </dt>
                        <dd>
                            {number(item.value)}
                            {item.sheet !== undefined && (
                                <small className="rm-sheet">
                                    Planilha {number(item.sheet)}
                                </small>
                            )}
                        </dd>
                        {item.note && <dd className="rm-note">{item.note}</dd>}
                    </div>
                ))}
            </dl>
        </section>
    );
}

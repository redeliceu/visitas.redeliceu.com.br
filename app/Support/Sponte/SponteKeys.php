<?php

namespace App\Support\Sponte;

/**
 * Chaves de cruzamento lead ↔ aluno do Sponte (D-067), sempre com hash:
 * nenhum nome, telefone ou e-mail em texto sai do Sponte nem é gravado.
 *
 * A normalização daqui precisa ser idêntica à da view
 * `vw_visitas_matricula_chaves` (database/sql/sponte_view_chaves.sql).
 */
final class SponteKeys
{
    private const ACCENTS = [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n',
    ];

    /** Primeiro nome em minúsculas, sem acento, só letras a-z. */
    public static function firstName(?string $name): ?string
    {
        $name = strtr(mb_strtolower(trim((string) $name)), self::ACCENTS);

        return preg_match('/[a-z]+/', $name, $match) === 1 ? $match[0] : null;
    }

    /** DDD + últimos 8 dígitos (ignora o 9 extra e o 55). */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone) ?? '';

        if (in_array(strlen($digits), [12, 13], true) && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        return in_array(strlen($digits), [10, 11], true)
            ? substr($digits, 0, 2).substr($digits, -8)
            : null;
    }

    public static function email(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return str_contains($email, '@') ? $email : null;
    }

    public static function hash(?string $value): ?string
    {
        $secret = (string) config('services.sponte.chave_segredo');

        if ($value === null || $value === '' || $secret === '') {
            return null;
        }

        return hash('sha256', $secret.':'.$value);
    }

    /**
     * @return array{nome_nasc: ?string, nome: ?string, telefones: list<string>, email: ?string}
     */
    public static function forLead(?string $student, ?string $birth, ?string $phone, ?string $phone2, ?string $email): array
    {
        $first = self::firstName($student);
        $birth = $birth !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $birth) === 1 ? substr($birth, 0, 10) : null;

        return [
            'nome_nasc' => $first !== null && $birth !== null ? self::hash($first.'|'.$birth) : null,
            'nome' => self::hash($first),
            'telefones' => array_values(array_unique(array_filter([
                self::hash(self::phone($phone)),
                self::hash(self::phone($phone2)),
            ]))),
            'email' => self::hash(self::email($email)),
        ];
    }

    public static function enabled(): bool
    {
        return (string) config('services.sponte.chave_segredo') !== '';
    }
}

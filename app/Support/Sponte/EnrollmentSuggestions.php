<?php

namespace App\Support\Sponte;

use App\Models\Lead;
use App\Models\MatriculaConferencia;
use App\Models\SponteMatricula;
use App\Support\LeadStatuses;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sugestão do contrato do Sponte para a conferência de matrícula (D-067).
 * Só sugere: quem dá a baixa é sempre o vendedor.
 *
 * Casa por unidade, tipo de contrato e janela de data, com:
 * - "nome_nasc": primeiro nome do aluno + data de nascimento; ou
 * - "contato": primeiro nome do aluno + telefone ou e-mail do cadastro.
 */
final class EnrollmentSuggestions
{
    public const DAYS_BEFORE = 60;

    public const DAYS_AFTER = 90;

    public const LIMIT = 3;

    public static function enabled(): bool
    {
        return (bool) config('services.sponte.sugestoes_enabled') && SponteKeys::enabled();
    }

    /**
     * @return list<array{contrato_id: int, data_matricula: ?string, situacao: ?string, criterio: string}>
     */
    public function forLead(Lead $lead, CarbonInterface $reference): array
    {
        $keys = SponteKeys::forLead(
            $lead->aluno,
            $lead->nascimento ? CarbonImmutable::parse($lead->nascimento)->toDateString() : null,
            $lead->telefone,
            $lead->telefone_secundario,
            $lead->email,
        );
        $contacts = array_values(array_filter([...$keys['telefones'], $keys['email']]));

        if ($keys['nome_nasc'] === null && ($keys['nome'] === null || $contacts === [])) {
            return [];
        }

        $type = $lead->tipo_matricula === LeadStatuses::TIPO_REMATRICULA ? SponteMatricula::REMATRICULA : SponteMatricula::MATRICULA;
        $taken = MatriculaConferencia::query()
            ->whereNotNull('sponte_contrato_id')
            ->where('lead_id', '!=', $lead->id)
            ->pluck('sponte_contrato_id');

        /** @var Collection<int, SponteMatricula> $rows */
        $rows = SponteMatricula::query()
            ->where('unidade_id', $lead->unidade_id)
            ->where(fn (Builder $query) => $query->where('tipo', $type)->orWhereNull('tipo'))
            ->whereBetween('data_matricula', [
                $reference->copy()->subDays(self::DAYS_BEFORE)->toDateString(),
                $reference->copy()->addDays(self::DAYS_AFTER)->toDateString(),
            ])
            ->whereNotIn('contrato_id', $taken)
            ->where(function (Builder $query) use ($keys, $contacts): void {
                if ($keys['nome_nasc'] !== null) {
                    $query->orWhere('chave_nome_nasc', $keys['nome_nasc']);
                }

                if ($keys['nome'] !== null && $contacts !== []) {
                    $query->orWhere(fn (Builder $byContact) => $byContact
                        ->where('chave_nome', $keys['nome'])
                        ->where(fn (Builder $any) => $any
                            ->whereIn('chave_tel1', $contacts)
                            ->orWhereIn('chave_tel2', $contacts)
                            ->orWhereIn('chave_email', $contacts)));
                }
            })
            ->orderBy('data_matricula')
            ->limit(self::LIMIT)
            ->get();

        return array_values($rows->map(fn (SponteMatricula $row): array => [
            'contrato_id' => (int) $row->contrato_id,
            'data_matricula' => $row->data_matricula,
            'situacao' => $row->situacao,
            'criterio' => $keys['nome_nasc'] !== null && $row->chave_nome_nasc === $keys['nome_nasc'] ? 'nome_nasc' : 'contato',
        ])->all());
    }

    /**
     * @return list<array{contrato_id: int, data_matricula: ?string, situacao: ?string, criterio: string}>
     */
    public function forCheck(MatriculaConferencia $check): array
    {
        $lead = $check->lead;

        return $lead === null ? [] : $this->forLead($lead, $check->matriculado_em);
    }
}

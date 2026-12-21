<?php

namespace App\Support;

use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\LeadHistory;
use App\Models\LeadStatus;
use App\Models\LeadStatusHistory;
use App\Models\Matricula;
use App\Models\Serie;
use App\Models\Turma;
use App\Models\Turno;
use App\Models\User;
use App\Models\Visita;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Ficha da família (Fase 2 da área do vendedor): dados da lead, etapa,
 * ação principal, linha do tempo única e vagas das turmas da unidade.
 */
class FamilyFileService
{
    /**
     * @return array<string, mixed>
     */
    public function build(Lead $lead, User $user): array
    {
        $lead->loadMissing([
            'unidade:id,nome',
            'vendedor:id,nome',
            'serie:id,nome',
            'ciclo:id,nome',
            'turno:id,nome',
            'status:id,nome',
            'statusHistories.fromStatus:id,nome',
            'statusHistories.toStatus:id,nome',
            'statusHistories.changedBy:id,name',
            'editHistories.user:id,name',
            'followUps.user:id,name',
            'agendamentos.vendedor:id,nome',
            'visitas.vendedor:id,nome',
            'visitas.matriculas.turma:id,nome,periodo',
        ]);

        $stage = LeadStage::forStatus($lead->status?->nome);
        $openAppointment = $lead->agendamentos
            ->where('status', 'Agendado')
            ->sortByDesc(fn (Agendamento $item): string => $this->date($item->getAttribute('data')) ?? '')
            ->first();
        $enrollableVisit = $lead->visitas
            ->filter(fn (Visita $visit): bool => $visit->matriculas->where('status', 'Ativa')->isEmpty()
                && ! in_array($visit->status, ['Sem Interesse', 'Perdido'], true))
            ->sortByDesc(fn (Visita $visit): string => $this->date($visit->getAttribute('data')) ?? '')
            ->first();

        return [
            'lead' => [
                'id' => $lead->id,
                'responsavel' => $lead->responsavel,
                'aluno' => $lead->aluno,
                'telefone' => $lead->telefone,
                'telefone_secundario' => $lead->telefone_secundario,
                'email' => $lead->email,
                'unidade_id' => $lead->unidade_id,
                'unidade' => $lead->unidade?->nome,
                'vendedor_id' => $lead->vendedor_id,
                'vendedor' => $lead->vendedor?->nome,
                'status_id' => $lead->status_id,
                'status' => $lead->status?->nome,
                'negociando' => (bool) $lead->negociando,
                'nao_responde' => (bool) $lead->nao_responde,
                'tipo_matricula' => $lead->tipo_matricula,
                'motivo_perda' => $lead->motivo_perda,
                'serie' => $lead->serie?->nome,
                'ciclo' => $lead->ciclo?->nome,
                'turno' => $lead->turno?->nome,
                'origem' => $lead->getAttribute('origem'),
                'canal_mkt' => $lead->canal_mkt,
                'canal_contato' => $lead->canal_contato,
                'data' => $this->date($lead->getAttribute('data')),
                'retorno_data' => $this->date($lead->getAttribute('retorno_data')),
                'data_matricula' => $this->date($lead->getAttribute('data_matricula')),
                'observacoes' => $lead->observacoes,
            ],
            // Mesmo formato do formulário da tela de Leads, para editar no lugar.
            'form' => $this->form($lead),
            'stage' => $stage,
            'path' => collect(LeadStage::PATH)
                ->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])
                ->values()
                ->all(),
            'stageLabel' => LeadStage::LABELS[$stage],
            'openAppointment' => $openAppointment === null ? null : [
                'id' => $openAppointment->id,
                'data' => $this->date($openAppointment->getAttribute('data')),
                'horario' => $this->time($openAppointment->getAttribute('horario')),
            ],
            'enrollableVisit' => $enrollableVisit === null ? null : [
                'id' => $enrollableVisit->id,
                'data' => $this->date($enrollableVisit->getAttribute('data')),
            ],
            'timeline' => $this->timeline($lead),
            'classes' => $this->classes($lead),
            'canClaim' => config('visitas.lead_claim') && $lead->vendedor_id === null,
            'options' => [
                'series' => Serie::query()->where('ativo', true)->orderBy('nome')->get(['id', 'nome']),
                'shifts' => Turno::query()->where('ativo', true)->orderBy('nome')->get(['id', 'nome']),
                'statuses' => LeadStatus::query()->where('ativo', true)->orderBy('ordem')->get(['id', 'nome']),
                'motivosPerda' => LeadStatuses::MOTIVOS_PERDA,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function form(Lead $lead): array
    {
        $value = fn (mixed $item): string => $item === null ? '' : (string) $item;

        return [
            'unidade_id' => $value($lead->unidade_id),
            'vendedor_id' => $value($lead->vendedor_id),
            'data' => $this->date($lead->getAttribute('data')) ?? '',
            'responsavel' => $value($lead->responsavel),
            'telefone' => $value($lead->telefone),
            'telefone_secundario' => $value($lead->telefone_secundario),
            'email' => $value($lead->email),
            'aluno' => $value($lead->aluno),
            'idade' => $value($lead->idade),
            'nascimento' => $this->date($lead->getAttribute('nascimento')) ?? '',
            'serie_id' => $value($lead->serie_id),
            'ciclo_id' => $value($lead->ciclo_id),
            'turno_id' => $value($lead->turno_id),
            'canal_mkt' => $value($lead->canal_mkt),
            'canal_contato' => $value($lead->canal_contato),
            'status_id' => $value($lead->status_id),
            'negociando' => $lead->negociando ? '1' : '0',
            'nao_responde' => $lead->nao_responde ? '1' : '0',
            'tipo_matricula' => $value($lead->tipo_matricula),
            'motivo_perda' => $value($lead->motivo_perda),
            'retorno_data' => $this->date($lead->getAttribute('retorno_data')) ?? '',
            'observacoes' => $value($lead->observacoes),
            'data_matricula' => $this->date($lead->getAttribute('data_matricula')) ?? '',
            'desconto' => $lead->getAttribute('desconto') === null ? '' : (string) (int) $lead->getAttribute('desconto'),
        ];
    }

    /**
     * Linha do tempo única, do mais recente para o mais antigo.
     *
     * @return list<array{tipo: string, em: string, titulo: string, texto: string|null, autor: string|null}>
     */
    private function timeline(Lead $lead): array
    {
        $items = [];

        foreach ($lead->statusHistories as $history) {
            /** @var LeadStatusHistory $history */
            $items[] = $this->item(
                'situacao',
                $history->getAttribute('changed_at'),
                $history->fromStatus === null
                    ? 'Lead criada como '.$history->toStatus->nome
                    : 'Situação: '.$history->fromStatus->nome.' → '.$history->toStatus->nome,
                null,
                $history->changedBy?->name,
            );
        }

        foreach ($lead->editHistories as $history) {
            /** @var LeadHistory $history */
            $raw = $history->getAttribute('changes');
            $changes = [];

            foreach (is_array($raw) ? $raw : [] as $change) {
                if (! is_array($change) || ($change['field'] ?? null) === 'Situação') {
                    continue;
                }

                $changes[] = ($change['field'] ?? 'Campo').': '.$this->changeValue($change['old'] ?? null).' → '.$this->changeValue($change['new'] ?? null);
            }

            if ($changes === []) {
                continue;
            }

            $items[] = $this->item('edicao', $history->getAttribute('created_at'), 'Dados alterados', implode(' · ', $changes), $history->user?->name);
        }

        foreach ($lead->followUps as $note) {
            /** @var LeadFollowUp $note */
            $return = $this->date($note->getAttribute('proximo_retorno'));
            $items[] = $this->item(
                'contato',
                $note->getAttribute('created_at'),
                $return === null ? 'Contato registrado' : 'Contato registrado · retorno em '.CarbonImmutable::parse($return)->format('d/m/Y'),
                $note->texto,
                $note->user?->name,
            );
        }

        foreach ($lead->agendamentos as $appointment) {
            /** @var Agendamento $appointment */
            $when = trim(($this->dateLabel($appointment->getAttribute('data')) ?? '').' '.($this->time($appointment->getAttribute('horario')) ?? ''));
            $items[] = $this->item(
                'agendamento',
                $appointment->getAttribute('created_at'),
                'Visita agendada para '.$when.' · '.$appointment->status,
                $appointment->observacoes,
                $appointment->vendedor?->nome,
            );
        }

        foreach ($lead->visitas as $visit) {
            /** @var Visita $visit */
            $items[] = $this->item(
                'visita',
                $visit->getAttribute('data'),
                'Visita em '.($this->dateLabel($visit->getAttribute('data')) ?? '—').' · '.$visit->status,
                $visit->observacoes,
                $visit->vendedor?->nome,
            );

            foreach ($visit->matriculas as $enrollment) {
                /** @var Matricula $enrollment */
                $class = $enrollment->turma === null ? 'sem turma' : $enrollment->turma->nome.' ('.$enrollment->turma->periodo.')';
                $items[] = $this->item(
                    'matricula',
                    $enrollment->getAttribute('created_at'),
                    'Matrícula '.mb_strtolower($enrollment->status).' · '.$class,
                    null,
                    null,
                );
            }
        }

        $items = array_values(array_filter($items, fn (array $item): bool => $item['em'] !== ''));
        usort($items, fn (array $a, array $b): int => strcmp($b['em'], $a['em']));

        return $items;
    }

    /**
     * Turmas da unidade com vagas livres; as que parecem da série da lead primeiro.
     *
     * @return list<array{id: int, nome: string, periodo: string, vagas: int, da_serie: bool}>
     */
    private function classes(Lead $lead): array
    {
        $serie = mb_strtolower((string) $lead->serie?->nome);

        $classes = Turma::query()
            ->where('unidade_id', $lead->unidade_id)
            ->withCount(['matriculas as ativas' => fn ($query) => $query->where('status', 'Ativa')])
            ->orderBy('nome')
            ->get(['id', 'nome', 'periodo', 'capacidade'])
            ->map(fn (Turma $class): array => [
                'id' => $class->id,
                'nome' => $class->nome,
                'periodo' => $class->periodo,
                'vagas' => max(0, $class->capacidade - (int) $class->getAttribute('ativas')),
                'da_serie' => $serie !== '' && str_contains(mb_strtolower($class->nome), $serie),
            ])
            ->sortByDesc('da_serie')
            ->values()
            ->all();

        return array_values($classes);
    }

    /**
     * @return array{tipo: string, em: string, titulo: string, texto: string|null, autor: string|null}
     */
    private function item(string $type, mixed $at, string $title, ?string $text, ?string $author): array
    {
        return [
            'tipo' => $type,
            'em' => $at === null ? '' : CarbonImmutable::parse($at)->format('Y-m-d H:i:s'),
            'titulo' => $title,
            'texto' => $text === null || trim($text) === '' ? null : $text,
            'autor' => $author,
        ];
    }

    /**
     * Valor de uma alteração para leitura: datas gravadas como "2026-12-02
     * 00:00:00" aparecem como 02/12/2026.
     */
    private function changeValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $text = (string) $value;

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]00:00(?::00)?)?$/', $text, $parts) === 1) {
            return $parts[3].'/'.$parts[2].'/'.$parts[1];
        }

        return $text;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : substr((string) $value, 0, 10);
    }

    private function dateLabel(mixed $value): ?string
    {
        $date = $this->date($value);

        return $date === null ? null : CarbonImmutable::parse($date)->format('d/m/Y');
    }

    private function time(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : substr((string) $value, 0, 5);
    }
}

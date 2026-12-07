<?php

namespace App\Support\SellFlux;

use App\Models\SellfluxAtendimento;
use App\Models\Unidade;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Lê os atendimentos recentes de uma unidade e guarda só os horários da
 * primeira resposta (D-051).
 * Robôs, IA, notas internas e envios com erro são ignorados. O texto das
 * mensagens é descartado assim que a resposta da SellFlux é lida.
 */
class SellFluxTimeCollector
{
    /** A SellFlux não devolve mais de 30 itens por página nestas rotas. */
    private const PER_PAGE = 30;

    private const MAX_CHAT_PAGES = 400;

    private const MAX_MESSAGE_PAGES = 40;

    /** Mensagens escritas por pessoas da equipe: pelo sistema ou pelo aparelho. */
    private const HUMAN_ORIGINS = ['team', 'device'];

    private const FINISHED_STATUS = 3;

    public function __construct(private readonly SellFluxAttendants $attendants) {}

    /**
     * @return array<string, int> só contagens, nunca dados pessoais
     *
     * @throws SellFluxRequestFailed quando a SellFlux recusa o token ou a lista falha
     */
    public function collect(Unidade $unit, SellFluxClient $client, int $days, int $limit, bool $dryRun): array
    {
        $counts = array_fill_keys(['listados', 'consultados', 'novos', 'adiados', 'falhas', 'atendentes_novos'], 0);
        $chats = $this->chats($client, $days);
        $counts['listados'] = $chats->count();

        $stored = SellfluxAtendimento::query()
            ->where('unidade_id', $unit->id)
            ->whereIn('attendance_id', $chats->keys()->all())
            ->get(['attendance_id', 'concluido', 'consultado_em'])
            ->keyBy('attendance_id');

        if (! $dryRun) {
            foreach ($chats->pluck('atendente')->filter()->unique('id') as $attendant) {
                $counts['atendentes_novos'] += $this->attendants->remember($unit, $attendant['id'], $attendant['nome']) ? 1 : 0;
            }
        }

        // O que já está concluído não é lido de novo. Os novos vêm antes e,
        // depois, os pendentes consultados há mais tempo.
        $queue = $chats
            ->reject(fn (array $chat, int $id): bool => (bool) $stored->get($id)?->concluido)
            ->sortBy(fn (array $chat, int $id): int => $stored->get($id)?->consultado_em->getTimestamp() ?? 0);

        $counts['adiados'] = max(0, $queue->count() - $limit);

        foreach ($queue->take($limit) as $id => $chat) {
            $counts['consultados']++;

            try {
                $answer = $this->firstReply($client, $id, $chat['atendente']['id'] ?? null);
            } catch (SellFluxRequestFailed $exception) {
                if ($exception->isAuthenticationFailure()) {
                    throw $exception;
                }

                $counts['falhas']++;

                continue;
            }

            $counts['novos'] += $stored->has($id) ? 0 : 1;

            if (! $dryRun) {
                SellfluxAtendimento::query()->updateOrCreate(
                    ['unidade_id' => $unit->id, 'attendance_id' => $id],
                    [
                        ...$answer,
                        // Encerrado sem resposta não vai mais receber uma.
                        'concluido' => $answer['concluido'] || $chat['encerrado'],
                        'aberto_em' => $chat['aberto_em'],
                        'consultado_em' => now(),
                    ],
                );
            }
        }

        return $counts;
    }

    /**
     * Atendimentos abertos nos últimos dias, por id. O telefone e os demais
     * dados do cliente que vêm na lista não são lidos.
     *
     * @return Collection<int, array{aberto_em: CarbonImmutable, encerrado: bool, atendente: array{id: string, nome: mixed}|null}>
     *
     * @throws SellFluxRequestFailed
     */
    private function chats(SellFluxClient $client, int $days): Collection
    {
        $found = [];
        $query = [
            'limit' => self::PER_PAGE,
            'start_date' => CarbonImmutable::now()->subDays($days)->toDateString(),
            'end_date' => CarbonImmutable::now()->toDateString(),
        ];

        for ($page = 1; $page <= self::MAX_CHAT_PAGES; $page++) {
            $items = $this->items($client->get('/api/v1/contact/chats', [...$query, 'page' => $page]));

            foreach ($items as $item) {
                $id = (int) data_get($item, 'attendance_id');
                $openedAt = $this->date(data_get($item, 'created_at'));

                if ($id <= 0 || $openedAt === null) {
                    continue;
                }

                $userId = data_get($item, 'user_attending.id');

                $found[$id] = [
                    'aberto_em' => $openedAt,
                    'encerrado' => data_get($item, 'attendant_kind') === 'finished'
                        || (int) data_get($item, 'status') === self::FINISHED_STATUS,
                    'atendente' => is_int($userId) || (is_string($userId) && $userId !== '')
                        ? ['id' => (string) $userId, 'nome' => data_get($item, 'user_attending.name')]
                        : null,
                ];
            }

            if (count($items) < self::PER_PAGE) {
                break;
            }
        }

        return collect($found);
    }

    /**
     * Quando o cliente escreveu primeiro e quando uma pessoa respondeu. Se a
     * conversa começou pela equipe não há primeira resposta a medir.
     *
     * @return array{sellflux_user_id: string|null, perguntado_em: CarbonImmutable|null, respondido_em: CarbonImmutable|null, concluido: bool}
     *
     * @throws SellFluxRequestFailed
     */
    private function firstReply(SellFluxClient $client, int $attendanceId, ?string $attending): array
    {
        $messages = [];
        $complete = false;

        // A primeira página traz as mensagens mais recentes: o começo da
        // conversa está na última.
        for ($page = 1; $page <= self::MAX_MESSAGE_PAGES; $page++) {
            $items = $this->items($client->get("/api/v1/contact/attendances/{$attendanceId}/messages", [
                'page' => $page,
                'limit' => self::PER_PAGE,
            ]));

            foreach ($items as $item) {
                $origin = data_get($item, 'from');
                $at = $this->date(data_get($item, 'created_at'));

                if ($at === null || data_get($item, 'internal') || data_get($item, 'send_error')
                    || ! in_array($origin, ['client', ...self::HUMAN_ORIGINS], true)) {
                    continue;
                }

                $userId = data_get($item, 'user_id');
                $messages[] = [
                    'at' => $at,
                    'client' => $origin === 'client',
                    'user' => is_int($userId) || (is_string($userId) && $userId !== '') ? (string) $userId : $attending,
                ];
            }

            if (count($items) < self::PER_PAGE) {
                $complete = true;

                break;
            }
        }

        $none = ['sellflux_user_id' => $attending, 'perguntado_em' => null, 'respondido_em' => null];
        $ordered = collect($messages)->sortBy(fn (array $message): int => $message['at']->getTimestamp())->values();
        $first = $ordered->first();

        // Conversa longa demais para ler o começo, ou iniciada pela equipe.
        if (! $complete || ($first !== null && ! $first['client'])) {
            return [...$none, 'concluido' => true];
        }

        if ($first === null) {
            return [...$none, 'concluido' => false];
        }

        $reply = $ordered->first(fn (array $message): bool => ! $message['client']);

        return [
            'sellflux_user_id' => $reply['user'] ?? $attending,
            'perguntado_em' => $first['at'],
            'respondido_em' => $reply['at'] ?? null,
            'concluido' => $reply !== null,
        ];
    }

    /**
     * @param  array<mixed>  $response
     * @return array<mixed>
     */
    private function items(array $response): array
    {
        $items = data_get($response, 'data');

        return is_array($items) && array_is_list($items) ? $items : [];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}

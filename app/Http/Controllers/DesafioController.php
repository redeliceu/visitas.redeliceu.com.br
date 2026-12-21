<?php

namespace App\Http\Controllers;

use App\Models\Campanha;
use App\Models\Desafio;
use App\Models\DesafioComentario;
use App\Models\DesafioReacao;
use App\Models\Lead;
use App\Models\Matricula;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\Desafios\ChallengeScoreboard;
use App\Support\Desafios\MonthlyRanking;
use App\Support\UnitAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Desafios entre unidades — "Missão Matrícula" (D-043). Regras de apuração no
 * Regulamento, implementadas em ChallengeScoreboard.
 *
 * @phpstan-import-type Linha from ChallengeScoreboard
 */
class DesafioController extends Controller
{
    public const TITULOS = [
        Desafio::TIPO_META_UNIDADE => 'Meta da escola',
        Desafio::TIPO_CORRIDA => 'Corrida até a Lua',
        Desafio::TIPO_MAIS_MATRICULAS => 'Mais matrículas',
        Desafio::TIPO_MAIS_VISITAS => 'Mais visitas',
        Desafio::TIPO_MELHOR_VENDEDOR => 'Melhor vendedor',
        Desafio::TIPO_CONVERSAO_VISITA_MATRICULA => 'Conversão de visitas em matrícula',
        Desafio::TIPO_CONVERSAO_LEAD_VISITA => 'Conversão de leads em visitas',
    ];

    public function __construct(
        private readonly UnitAccess $unitAccess,
        private readonly ChallengeScoreboard $scoreboard,
    ) {}

    public function index(Request $request, MonthlyRanking $ranking): Response
    {
        $user = $this->user($request);
        $now = CarbonImmutable::now();
        $numbers = $user->isMaster();
        $ownUnits = $this->ownUnitIds($user);

        $open = Desafio::query()
            ->whereNull('congelado_em')
            ->whereNull('cancelado_em')
            ->orderBy('inicio')
            ->get();
        $closed = Desafio::query()
            ->whereNotNull('congelado_em')
            ->whereNull('cancelado_em')
            ->latest('congelado_em')
            ->limit(6)
            ->get();

        $unitNames = Unidade::query()->pluck('nome', 'id');
        $feed = collect();
        $challenges = $open->map(function (Desafio $desafio) use ($now, $unitNames, $numbers, $ownUnits, &$feed): array {
            $placar = $this->placar($desafio);
            // Lance a lance permitiria contar o realizado: só o master recebe (D-048).
            if ($numbers && ! $desafio->porVendedor() && $desafio->status($now) === Desafio::STATUS_ATIVO) {
                foreach ($placar['rows'] as $row) {
                    foreach ($row['registros'] as $registro) {
                        $feed->push([
                            'key' => $desafio->id.'-'.$registro['fonte'].'-'.$registro['id'],
                            'unidade' => $unitNames->get($row['unidade_id']) ?? $row['rotulo'],
                            'unidade_id' => $row['unidade_id'],
                            'texto' => $desafio->contaVisitas() ? 'registrou uma visita' : 'fez uma matrícula',
                            'desafio' => $desafio->titulo,
                            'em' => $registro['em'],
                        ]);
                    }
                }
            }

            return $this->summary($desafio, $placar, $now, $numbers, $ownUnits);
        })->values();

        $finished = $closed->map(fn (Desafio $desafio): array => $this->summary($desafio, $this->placar($desafio), $now, $numbers, $ownUnits))->values();

        return Inertia::render('desafios/index', [
            ...$this->layoutProps($user),
            'challenges' => $challenges,
            'crew' => $this->weeklyCrew($now, $numbers, $ownUnits),
            'crewCounts' => Vendedor::query()
                ->where('ativo', true)
                ->selectRaw('unidade_id, count(*) as total')
                ->groupBy('unidade_id')
                ->pluck('total', 'unidade_id')
                ->map(fn ($total): int => (int) $total)
                ->all(),
            'reactions' => $this->reactionsFor($open->modelKeys(), $user),
            'finished' => $finished,
            'ranking' => $ranking->build($now),
            'month' => ucfirst($now->settings(['locale' => 'pt_BR'])->translatedFormat('F')),
            'feed' => $feed->unique('key')->sortByDesc('em')->take(8)->values(),
            'reactionTotals' => $this->reactionTotals($open->concat($closed)->modelKeys()),
            'canManage' => $user->isMaster(),
            'tipos' => self::TITULOS,
            'goals' => $user->isMaster() ? $this->goals($now) : [],
        ]);
    }

    public function show(Request $request, Desafio $desafio): Response
    {
        $user = $this->user($request);
        $now = now();
        $placar = $this->placar($desafio);
        $unitNames = Unidade::query()->pluck('nome', 'id');
        $numbers = $user->isMaster();
        $ownUnits = $this->ownUnitIds($user);

        $lances = collect($numbers ? $placar['rows'] : [])
            ->flatMap(fn (array $row) => collect($row['registros'])->map(fn (array $registro): array => [
                'key' => $row['key'].'-'.$registro['fonte'].'-'.$registro['id'],
                'rotulo' => $desafio->porVendedor() ? $row['rotulo'] : ($unitNames->get($row['unidade_id']) ?? $row['rotulo']),
                'unidade_id' => $row['unidade_id'],
                'em' => $registro['em'],
            ]))
            ->sortByDesc('em')
            ->take(15)
            ->values();

        return Inertia::render('desafios/show', [
            ...$this->layoutProps($user),
            'challenge' => $this->summary($desafio, $placar, $now, $numbers, $ownUnits),
            'lances' => $lances,
            'comments' => $desafio->comentarios()
                ->with('user:id,name')
                ->limit(50)
                ->get()
                ->map(fn (DesafioComentario $comment): array => [
                    'id' => $comment->id,
                    'texto' => $comment->texto,
                    'autor' => $comment->user->name ?? 'Usuário',
                    'em' => $comment->created_at?->toIso8601String(),
                    'pode_remover' => $user->isMaster() || $comment->user_id === $user->id,
                ]),
            'reactions' => $this->reactionsFor([$desafio->id], $user)[$desafio->id],
            'audit' => $user->isMaster() ? $this->audit($desafio, $placar) : null,
            'canManage' => $user->isMaster(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $individual = $request->input('tipo') === Desafio::TIPO_META_UNIDADE;
        // Retroativo (R-05): o início pode estar no passado, sem limite, e conta desde 00:00 daquele dia.
        $retroativo = $request->boolean('retroativo');
        $hoje = Desafio::hojeBrasilia()->toDateString();
        $data = $request->validate([
            'tipo' => ['required', Rule::in(array_diff(Desafio::TIPOS, [Desafio::TIPO_MELHOR_VENDEDOR]))],
            'retroativo' => ['nullable', 'boolean'],
            'titulo' => ['nullable', 'string', 'max:120'],
            'referencia' => ['nullable', Rule::in(['hoje', 'semana', 'mes', 'campanha', 'datas'])],
            'metrica' => ['nullable', Rule::in(Desafio::METRICAS)],
            'por_vendedor' => ['nullable', 'boolean'],
            'disputa' => ['nullable', Rule::in(Desafio::DISPUTAS)],
            'metas' => [Rule::requiredIf($individual), 'nullable', 'array'],
            'metas.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'alvo' => [Rule::requiredIf($request->input('tipo') === Desafio::TIPO_CORRIDA), 'nullable', 'integer', 'min:1', 'max:500'],
            // "Hoje" é o dia em Brasília.
            'inicio' => $retroativo
                ? ['required', 'date_format:Y-m-d', 'before_or_equal:'.$hoje]
                : ['required', 'date_format:Y-m-d', 'after_or_equal:'.$hoje],
            'fim' => ['required', 'date_format:Y-m-d', 'after_or_equal:inicio', 'after_or_equal:'.$hoje],
            'pontos' => ['required', 'integer', Rule::in(array_keys(Desafio::TABELA_PONTOS))],
            'premio' => ['nullable', 'string', 'max:160'],
        ], [
            'inicio.after_or_equal' => 'O desafio não pode começar no passado. Marque "Contar retroativo" para incluir dias anteriores.',
            'inicio.before_or_equal' => 'Com "Contar retroativo", o início precisa ser hoje ou antes.',
            'fim.after_or_equal' => 'O fim precisa ser hoje ou depois, e igual ou depois do início.',
            'alvo.required' => 'Informe quantas matrículas a corrida exige.',
            'metas.required' => 'Informe a meta de pelo menos uma escola.',
            'metas.*.integer' => 'A meta precisa ser um número inteiro.',
        ]);

        $unitIds = Unidade::query()->where('ativo', true)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($unitIds === []) {
            return back()->withErrors(['tipo' => 'Não há unidades ativas para participar.']);
        }

        // Missão individual: participam só as escolas ativas com meta informada (R-70).
        $metas = null;
        if ($individual) {
            $metas = [];
            foreach ($unitIds as $unitId) {
                $meta = (int) ($data['metas'][$unitId] ?? 0);
                if ($meta > 0) {
                    $metas[$unitId] = $meta;
                }
            }
            if ($metas === []) {
                return back()->withErrors(['metas' => 'Informe a meta de pelo menos uma escola.']);
            }
            $unitIds = array_map('intval', array_keys($metas));
        }

        // Sem retroativo, começa na hora da criação quando o início é hoje: nada anterior conta (R-04).
        // `inicio` e `fim` guardam a hora de parede de Brasília.
        $inicio = Carbon::parse($data['inicio'])->startOfDay();
        $agora = Carbon::parse(now()->setTimezone(Desafio::FUSO)->format('Y-m-d H:i:s'))->startOfMinute();
        if (! $retroativo && $inicio->lessThan($agora)) {
            $inicio = $agora;
        }

        $tipo = (string) $data['tipo'];
        $metrica = $individual ? (string) ($data['metrica'] ?? Desafio::METRICA_MATRICULAS) : null;
        $porVendedor = $request->boolean('por_vendedor');
        $disputa = $individual && $porVendedor ? (string) ($data['disputa'] ?? $metrica) : null;
        $alvo = $tipo === Desafio::TIPO_CORRIDA ? (int) $data['alvo'] : null;
        $titulo = trim((string) ($data['titulo'] ?? ''));
        if ($titulo === '') {
            $titulo = match (true) {
                $individual => ([
                    'hoje' => 'Meta do dia',
                    'semana' => 'Meta da semana',
                    'mes' => 'Meta do mês',
                    'campanha' => 'Meta da campanha',
                ][$data['referencia'] ?? ''] ?? 'Meta da escola').($metrica === Desafio::METRICA_VISITAS ? ' · visitas' : ''),
                $alvo === 1 => 'Primeira matrícula'.($porVendedor ? ' · vendedores' : ''),
                default => self::TITULOS[$tipo].($alvo ? " ({$alvo} matrículas)" : '').($porVendedor ? ' · vendedores' : ''),
            };
        }

        $desafio = Desafio::query()->create([
            'titulo' => $titulo,
            'tipo' => $tipo,
            'alvo' => $alvo,
            'inicio' => $inicio,
            'fim' => Carbon::parse($data['fim'])->endOfDay(),
            'pontos' => (int) $data['pontos'],
            'premio' => $data['premio'] ?? null,
            'unidade_ids' => $unitIds,
            'metas' => $metas,
            'metrica' => $metrica,
            'por_vendedor' => $porVendedor,
            'disputa' => $disputa,
            'criado_por' => $user->id,
        ]);

        return redirect()->route('desafios.show', $desafio)->with('success', 'Desafio lançado! Contagem regressiva iniciada.');
    }

    /**
     * Metas semanal e mensal de cada escola, base das missões individuais (D-044).
     * Mudar a meta aqui não altera missões já lançadas (R-71).
     */
    public function updateGoals(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'metas' => ['required', 'array'],
            'metas.*.unidade_id' => ['required', 'integer', 'exists:unidades,id'],
            'metas.*.semanal' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'metas.*.mensal' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ], [
            'metas.*.semanal.integer' => 'A meta semanal precisa ser um número inteiro.',
            'metas.*.mensal.integer' => 'A meta mensal precisa ser um número inteiro.',
        ]);

        foreach ($data['metas'] as $goal) {
            Unidade::query()->whereKey($goal['unidade_id'])->update([
                'meta_semanal' => ($goal['semanal'] ?? null) ?: null,
                'meta_mensal' => ($goal['mensal'] ?? null) ?: null,
            ]);
        }

        return back()->with('success', 'Metas das escolas salvas.');
    }

    public function cancel(Desafio $desafio): RedirectResponse
    {
        if ($desafio->congelado_em !== null || $desafio->cancelado_em !== null) {
            return back()->withErrors(['desafio' => 'Este desafio já foi encerrado e não pode ser cancelado.']);
        }

        $desafio->forceFill(['cancelado_em' => now()])->save();

        return redirect()->route('desafios.index')->with('success', 'Desafio cancelado; nenhum ponto será distribuído.');
    }

    public function comment(Request $request, Desafio $desafio): RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['texto' => ['required', 'string', 'max:500']]);

        DesafioComentario::query()->create([
            'desafio_id' => $desafio->id,
            'user_id' => $user->id,
            'texto' => trim($data['texto']),
        ]);

        return back();
    }

    public function destroyComment(Request $request, DesafioComentario $comentario): RedirectResponse
    {
        $user = $this->user($request);
        abort_unless($user->isMaster() || $comentario->user_id === $user->id, 403);
        $comentario->delete();

        return back();
    }

    public function react(Request $request, Desafio $desafio): RedirectResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['tipo' => ['required', Rule::in(DesafioReacao::TIPOS)]]);
        $existing = DesafioReacao::query()
            ->where('desafio_id', $desafio->id)
            ->where('user_id', $user->id)
            ->where('tipo', $data['tipo'])
            ->first();

        if ($existing) {
            $existing->delete();
        } else {
            DesafioReacao::query()->create([
                'desafio_id' => $desafio->id,
                'user_id' => $user->id,
                'tipo' => $data['tipo'],
            ]);
        }

        return back();
    }

    /**
     * @return list<int>
     */
    private function ownUnitIds(User $user): array
    {
        return $user->role === User::ROLE_GESTOR
            ? array_values(array_map('intval', $this->unitAccess->availableUnits($user)->modelKeys()))
            : [];
    }

    /**
     * Placar oficial quando congelado; senão, apura (R-43) e devolve o provisório.
     *
     * @return array{rows: list<Linha>, terminou_em: CarbonImmutable|null, descartes: array<string, int>, sem_vendedor: int, oficial: bool}
     */
    private function placar(Desafio $desafio): array
    {
        if ($desafio->cancelado_em === null && $desafio->congelado_em === null) {
            $this->scoreboard->apurar($desafio);
        }

        if ($desafio->congelado_em !== null) {
            return [
                'rows' => $this->scoreboard->frozenRows($desafio),
                'terminou_em' => $desafio->terminou_em ? CarbonImmutable::instance($desafio->terminou_em) : null,
                'descartes' => [],
                'sem_vendedor' => 0,
                'oficial' => true,
            ];
        }

        return [...$this->scoreboard->compute($desafio), 'oficial' => false];
    }

    /**
     * @param  array{rows: list<Linha>, terminou_em: CarbonImmutable|null, oficial: bool}  $placar
     * @param  list<int>  $ownUnits  unidades cujos números o gestor pode ver (D-049)
     * @return array<string, mixed>
     */
    private function summary(Desafio $desafio, array $placar, CarbonInterface $now, bool $numbers, array $ownUnits): array
    {
        $status = $desafio->status($now);
        $terminou = $placar['terminou_em'];

        return [
            'id' => $desafio->id,
            // O título automático da corrida traz a meta; sem os números, ela sai (D-048).
            'titulo' => $numbers ? $desafio->titulo : preg_replace('/\s*\(\d+ matrículas\)$/u', '', $desafio->titulo),
            'tipo' => $desafio->tipo,
            'modo' => $desafio->individual() ? 'individual' : 'geral',
            'alvo' => $numbers ? $desafio->alvo : null,
            'pontos' => $desafio->pontos,
            'premio' => $desafio->premio,
            'inicio' => $desafio->inicioInstante()->toIso8601String(),
            'fim' => $desafio->fimInstante()->toIso8601String(),
            'status' => $status,
            'oficial' => $placar['oficial'],
            'congelado_em' => $desafio->congelado_em?->toIso8601String(),
            'terminou_em' => $terminou?->toIso8601String(),
            'resultado_oficial_em' => $terminou?->addHours(Desafio::JANELA_CONFERENCIA_HORAS)->toIso8601String(),
            'unidade' => $desafio->disputa() === Desafio::DISPUTA_CONVERSAO_LEAD_VISITA || $desafio->contaVisitas() ? 'visitas' : 'matrículas',
            'por_vendedor' => $desafio->porVendedor(),
            'conversao' => $desafio->conversao(),
            'disputa_destaque' => $desafio->comDestaque() ? $desafio->disputaDestaque() : null,
            'rows' => collect($placar['rows'])->map(fn (array $row): array => [
                'key' => $row['key'],
                'unidade_id' => $row['unidade_id'],
                'rotulo' => $row['rotulo'],
                'meta' => $numbers || in_array((int) $row['unidade_id'], $ownUnits, true) ? $row['meta'] : null,
                'valor' => $numbers || in_array((int) $row['unidade_id'], $ownUnits, true) ? $row['valor'] : null,
                'base' => $numbers || in_array((int) $row['unidade_id'], $ownUnits, true) ? $row['base'] : null,
                'taxa' => $row['taxa'],
                'destaque' => $row['destaque'] === null ? null : [
                    ...$row['destaque'],
                    'valor' => $numbers || in_array((int) $row['unidade_id'], $ownUnits, true) ? $row['destaque']['valor'] : null,
                    'base' => $numbers || in_array((int) $row['unidade_id'], $ownUnits, true) ? $row['destaque']['base'] : null,
                ],
                'posicao' => $row['posicao'],
                'pontos' => $row['pontos'],
                'progresso' => $row['progresso'],
                'chegou' => $row['chegou'],
                'alcancado_em' => $row['alcancado_em']?->toIso8601String(),
            ])->values(),
        ];
    }

    /**
     * Lista do que contou e do que foi descartado, só para o master (R-61).
     *
     * @param  array{rows: list<Linha>, descartes: array<string, int>, sem_vendedor: int}  $placar
     * @return array<string, mixed>
     */
    private function audit(Desafio $desafio, array $placar): array
    {
        $registros = collect($placar['rows'])->flatMap(fn (array $row) => $row['registros']);
        $ids = $registros->where('fonte', ChallengeScoreboard::FONTE_SISTEMA)->pluck('id')->all();
        $leadIds = $registros->where('fonte', ChallengeScoreboard::FONTE_PLANILHA)->pluck('id')->all();
        $leadAlunos = Lead::query()->whereIn('id', $leadIds)->pluck('aluno', 'id');
        $sellerIds = collect($placar['rows'])->flatMap(fn (array $row) => collect($row['registros'])->pluck('vendedor_id'))->filter()->unique()->all();
        $sellers = Vendedor::query()->whereIn('id', $sellerIds)->pluck('nome', 'id');

        /** @var Collection<int, string|null> $alunos */
        $alunos = $desafio->registrosSaoVisitas()
            ? Visita::query()->whereIn('id', $ids)->pluck('aluno', 'id')
            : Matricula::query()->whereIn('id', $ids)->with(['lead:id,aluno', 'visita:id,aluno'])->get()
                ->mapWithKeys(fn (Matricula $m): array => [$m->id => $m->visita->aluno ?? $m->lead?->aluno]);

        return [
            'rows' => collect($placar['rows'])->map(fn (array $row): array => [
                'key' => $row['key'],
                'rotulo' => $row['rotulo'],
                'registros' => collect($row['registros'])->map(fn (array $registro): array => [
                    'id' => $registro['id'],
                    'em' => $registro['em'],
                    'fonte' => $registro['fonte'],
                    'aluno' => (match ($registro['fonte']) {
                        ChallengeScoreboard::FONTE_LINHA => $registro['aluno'] ?? null,
                        ChallengeScoreboard::FONTE_PLANILHA => $leadAlunos->get($registro['id']),
                        default => $alunos->get($registro['id']),
                    }) ?: 'Sem nome',
                    'vendedor' => $registro['vendedor_id'] ? ($sellers->get($registro['vendedor_id']) ?? 'Vendedor') : 'Sem vendedor',
                ])->values(),
            ])->values(),
            'descartes' => $placar['descartes'],
            'sem_vendedor' => $placar['sem_vendedor'],
        ];
    }

    /**
     * Reações por tipo de cada desafio, com a marca do que o usuário já reagiu.
     *
     * @param  array<int, int>  $ids
     * @return array<int, list<array{tipo: string, total: int, minha: bool}>>
     */
    private function reactionsFor(array $ids, User $user): array
    {
        $all = DesafioReacao::query()->whereIn('desafio_id', $ids)->get(['desafio_id', 'user_id', 'tipo']);
        $result = [];

        foreach ($ids as $id) {
            $mine = $all->where('desafio_id', $id);
            $result[$id] = array_map(fn (string $tipo): array => [
                'tipo' => $tipo,
                'total' => $mine->where('tipo', $tipo)->count(),
                'minha' => $mine->where('tipo', $tipo)->where('user_id', $user->id)->isNotEmpty(),
            ], DesafioReacao::TIPOS);
        }

        return $result;
    }

    /**
     * Vendedores com mais matrículas na semana (segunda até agora) e a sequência
     * de dias seguidos com matrícula (domingo não quebra a sequência).
     * A posição vem só do total da semana; quem empata divide a posição. A
     * sequência é à parte e não muda a posição.
     *
     * @param  list<int>  $ownUnits
     * @return list<array{vendedor_id: int, nome: string, unidade: string, posicao: int, empate: bool, matriculas: int|null, percentual: int, sequencia: int, ultima_matricula: string|null}>
     */
    private function weeklyCrew(CarbonImmutable $now, bool $numbers, array $ownUnits): array
    {
        $unitIds = array_values(Unidade::query()->where('ativo', true)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all());
        if ($unitIds === []) {
            return [];
        }

        // Semana, dias e sequência contados em Brasília; os `em` são instantes em UTC.
        $now = $now->setTimezone(Desafio::FUSO);
        $weekStart = $now->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
        $records = $this->scoreboard
            ->enrollments($unitIds, $now->subDays(45)->startOfDay()->utc(), $now->utc())
            ->filter(fn (array $record): bool => $record['vendedor_id'] !== null);

        $week = $records->filter(fn (array $record): bool => $record['em'] >= $weekStart->utc()->toIso8601String());
        $totals = $week->countBy(fn (array $record): int => (int) $record['vendedor_id']);
        $sellers = Vendedor::query()->with('unidade:id,nome')->findMany($totals->keys()->all())->keyBy('id');
        // Mais matrículas primeiro; no empate, ordem alfabética (estável).
        $name = fn (int $id): string => mb_strtolower((string) $sellers->get($id)?->nome);
        $ranking = $totals
            ->keys()
            ->sort(fn (int $a, int $b): int => [$totals->get($b), $name($a)] <=> [$totals->get($a), $name($b)])
            ->take(4)
            ->mapWithKeys(fn (int $id): array => [$id => (int) $totals->get($id)]);

        $best = max(1, (int) $ranking->max());
        $crew = [];
        foreach ($ranking as $sellerId => $total) {
            $days = $records
                ->filter(fn (array $record): bool => $record['vendedor_id'] === $sellerId)
                ->map(fn (array $record): string => CarbonImmutable::parse($record['em'])->setTimezone($now->getTimezone())->toDateString())
                ->unique()
                ->flip();

            $streak = 0;
            $day = $days->has($now->toDateString()) ? $now : $now->subDay();
            while (true) {
                if ($day->isSunday()) {
                    $day = $day->subDay();

                    continue;
                }
                if (! $days->has($day->toDateString())) {
                    break;
                }
                $streak++;
                $day = $day->subDay();
            }

            $seller = $sellers->get($sellerId);
            $crew[] = [
                'vendedor_id' => $sellerId,
                'nome' => $seller->nome ?? 'Vendedor',
                'unidade' => $seller?->unidade->nome ?? '',
                // Competição: 1º, 2º, 2º, 4º.
                'posicao' => 1 + $totals->filter(fn (int $value): bool => $value > $total)->count(),
                'empate' => $totals->filter(fn (int $value): bool => $value === $total)->count() > 1,
                'matriculas' => $numbers || in_array((int) $seller?->unidade_id, $ownUnits, true) ? $total : null,
                'percentual' => (int) round($total * 100 / $best),
                'sequencia' => $streak,
                'ultima_matricula' => $days->keys()->sort()->last(),
            ];
        }

        return $crew;
    }

    /**
     * Metas de cada escola ativa para preencher a missão individual: semanal e
     * mensal do cadastro; geral da campanha vigente da escola.
     *
     * @return list<array{unidade_id: int, nome: string, semanal: int|null, mensal: int|null, geral: int|null, geral_inicio: string|null, geral_fim: string|null}>
     */
    private function goals(CarbonImmutable $now): array
    {
        $units = Unidade::query()->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'meta_semanal', 'meta_mensal']);
        $today = Desafio::hojeBrasilia($now)->toDateString();
        $campaigns = Campanha::query()
            ->whereIn('unidade_id', $units->modelKeys())
            ->whereDate('inicio', '<=', $today)
            ->whereDate('fim', '>=', $today)
            ->orderByDesc('inicio')
            ->get(['id', 'unidade_id', 'inicio', 'fim', 'meta'])
            ->unique('unidade_id')
            ->keyBy('unidade_id');

        return array_values($units->map(function (Unidade $unit) use ($campaigns): array {
            $campaign = $campaigns->get($unit->id);

            return [
                'unidade_id' => $unit->id,
                'nome' => $unit->nome,
                'semanal' => $unit->meta_semanal,
                'mensal' => $unit->meta_mensal,
                'geral' => $campaign?->meta,
                'geral_inicio' => $campaign?->inicio?->toDateString(),
                'geral_fim' => $campaign?->fim?->toDateString(),
            ];
        })->all());
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function reactionTotals(array $ids): array
    {
        return DesafioReacao::query()
            ->whereIn('desafio_id', $ids)
            ->selectRaw('desafio_id, count(*) as total')
            ->groupBy('desafio_id')
            ->pluck('total', 'desafio_id')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /** @return array{units: Collection<int, array{id: int, nome: string}>, selectedUnitId: null} */
    private function layoutProps(User $user): array
    {
        return [
            'units' => $this->unitAccess->availableUnits($user)->map(fn (Unidade $unit): array => ['id' => $unit->id, 'nome' => $unit->nome])->values(),
            'selectedUnitId' => null,
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}

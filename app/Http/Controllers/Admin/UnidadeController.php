<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Ciclo;
use App\Models\SellfluxAtendente;
use App\Models\SponteMatricula;
use App\Models\Unidade;
use App\Models\User;
use App\Support\GoogleSheets\GoogleCredentialsMissing;
use App\Support\GoogleSheets\GoogleDriveClient;
use App\Support\GoogleSheets\GoogleDriveRequestFailed;
use App\Support\LegacyLeadImportService;
use App\Support\SellFlux\SellFluxClient;
use App\Support\SellFlux\SellFluxRequestFailed;
use App\Support\SheetCycles;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class UnidadeController extends Controller
{
    private const TOKEN_NOT_CONFIRMED = 'O token foi salvo, mas a SellFlux não respondeu para confirmá-lo. Tente salvar de novo mais tarde.';

    private const CONNECTION_CHECKS = [
        'os leads' => '/api/v1/contact/leads',
        'os atendimentos' => '/api/v1/contact/chats',
    ];

    public function index(): Response
    {
        return Inertia::render('admin/units', [
            'units' => Unidade::query()
                ->orderBy('nome')
                ->withCount(['sellfluxAtendentes as atendentes_pendentes' => fn ($query) => $query
                    ->where('situacao', SellfluxAtendente::PENDENTE)])
                ->get(['id', 'nome', 'ativo', 'sellflux_token', 'sellflux_project_id', 'sellflux_token_updated_at', 'planilha_google_id', 'planilha_ciclos', 'planilha_importada_em', 'sponte_banco', 'sponte_sincronizada_em', 'sponte_erro'])
                ->map(fn (Unidade $unit): array => [
                    'id' => $unit->id,
                    'nome' => $unit->nome,
                    'ativo' => $unit->ativo,
                    'sellflux_configurado' => $unit->hasSellfluxToken(),
                    'sellflux_projeto' => $unit->sellflux_project_id,
                    'sellflux_atualizado_em' => $unit->sellflux_token_updated_at?->format('d/m/Y H:i'),
                    'atendentes_pendentes' => (int) $unit->getAttribute('atendentes_pendentes'),
                    'planilha_url' => $unit->planilha_google_id !== null
                        ? 'https://docs.google.com/spreadsheets/d/'.$unit->planilha_google_id
                        : null,
                    'planilha_ciclos' => SheetCycles::of($unit),
                    'planilha_importada_em' => $unit->planilha_importada_em?->format('d/m/Y H:i'),
                    'sponte_banco' => $unit->sponte_banco,
                    'sponte_sincronizada_em' => $unit->sponte_sincronizada_em?->timezone('America/Sao_Paulo')->format('d/m/Y H:i'),
                    'sponte_erro' => $unit->sponte_erro,
                ]),
            'cycles' => Ciclo::query()->where('ativo', true)->orderBy('id')->get(['id', 'nome']),
            'googleServiceAccount' => GoogleDriveClient::serviceAccountEmail(),
            'googleImportEnabled' => (bool) config('services.google_sheets.import_enabled'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255', 'unique:unidades,nome'],
            ...$this->tokenRules(),
            ...$this->sheetRules(),
            ...$this->sponteRules(),
        ]);

        $unit = new Unidade(['nome' => $data['nome']]);
        $this->applySheet($unit, $data);
        $this->applySponte($unit, $data);
        $confirmed = $this->applyToken($unit, $data, $this->authenticatedUser($request));
        $unit->save();

        return $this->saved('Unidade criada.', $confirmed);
    }

    public function update(Request $request, Unidade $unidade): RedirectResponse
    {
        $data = $request->validate([
            'nome' => [
                'required', 'string', 'max:255',
                Rule::unique('unidades', 'nome')->ignore($unidade->id),
            ],
            ...$this->tokenRules(),
            ...$this->sheetRules(),
            ...$this->sponteRules($unidade),
        ]);

        $unidade->fill(['nome' => $data['nome']]);
        $this->applySheet($unidade, $data);
        $this->applySponte($unidade, $data);
        $confirmed = $this->applyToken($unidade, $data, $this->authenticatedUser($request));
        $changedBase = $unidade->isDirty('sponte_banco');
        $unidade->save();

        // Os contratos copiados eram da base anterior.
        if ($changedBase) {
            SponteMatricula::query()->where('unidade_id', $unidade->id)->delete();
        }

        return $this->saved('Unidade atualizada.', $confirmed);
    }

    public function setActive(Request $request, Unidade $unidade): RedirectResponse
    {
        $data = $request->validate([
            'ativo' => ['required', 'boolean'],
        ]);

        $unidade->update(['ativo' => $data['ativo']]);

        return back()->with('success', 'Status da unidade atualizado.');
    }

    /**
     * Reads, with the saved token, what the seller sync needs from SellFlux.
     * Response bodies are discarded, so no lead data reaches the page.
     */
    public function testSellflux(Unidade $unidade): RedirectResponse
    {
        try {
            $token = $unidade->sellfluxToken();
        } catch (DecryptException) {
            return back()->with('warning', 'Não foi possível ler o token salvo desta unidade. Cadastre-o de novo.');
        }

        if ($token === null) {
            return back()->with('warning', 'Esta unidade não tem token da SellFlux.');
        }

        $client = new SellFluxClient($token);

        try {
            $projectId = $client->projectId();
        } catch (SellFluxRequestFailed $exception) {
            return back()->with('warning', $exception->describeFor('dados do projeto'));
        }

        foreach (self::CONNECTION_CHECKS as $label => $path) {
            try {
                $client->get($path, ['limit' => 1]);
            } catch (SellFluxRequestFailed $exception) {
                return back()->with('warning', $exception->describeFor($label));
            }
        }

        if ($projectId !== null) {
            $unidade->forceFill(['sellflux_project_id' => $projectId])->save();
        }

        return back()->with('success', 'Conexão com a SellFlux funcionando: token aceito, leads e atendimentos acessíveis'
            .($projectId !== null ? " (projeto {$projectId})." : '.'));
    }

    /**
     * Downloads the unit's spreadsheet as the service account and runs a
     * simulation of the daily import (D-042). Only counts reach the page.
     */
    public function testSheet(Unidade $unidade, LegacyLeadImportService $importer): RedirectResponse
    {
        if ($unidade->planilha_google_id === null) {
            return back()->with('warning', 'Esta unidade não tem planilha Google cadastrada.');
        }

        $path = tempnam(sys_get_temp_dir(), 'planilha-');
        abort_if($path === false, 500);

        // Large spreadsheets take longer than a normal page request allows.
        @set_time_limit(300);
        @ini_set('memory_limit', '512M');

        try {
            $name = GoogleDriveClient::fromConfig()->downloadSpreadsheet($unidade->planilha_google_id, $path);
            $result = $importer->importFile($path, $unidade->id, null, fillOnly: true, dryRun: true);
        } catch (GoogleCredentialsMissing $exception) {
            return back()->with('warning', $exception->getMessage());
        } catch (GoogleDriveRequestFailed $exception) {
            return back()->with('warning', $exception->describe(GoogleDriveClient::serviceAccountEmail()));
        } catch (ValidationException $exception) {
            return back()->with('warning', 'A planilha foi baixada, mas não pôde ser lida: '.collect($exception->errors())->flatten()->first());
        } catch (Throwable $exception) {
            // Details go to the log; the page only gets the error type.
            report($exception);

            return back()->with('warning', 'A planilha foi baixada, mas a simulação falhou ('.class_basename($exception).'). Rode "php artisan planilhas:importar-leads --unidade='.$unidade->id.' --dry-run" no servidor para ver o detalhe no log.');
        } finally {
            @unlink($path);
        }

        return back()->with('success', sprintf(
            'Planilha "%s" acessível. Simulação da importação: %d lead(s) seriam criadas, %d completadas, %d agendamento(s) e %d visita(s) criados%s%s.',
            $name,
            $result['created'],
            $result['updated'],
            $result['appointments_created'],
            $result['visits_created'],
            $result['failed_rows'] === [] ? '' : '; '.count($result['failed_rows']).' linha(s) precisariam de revisão',
            $result['other_unit'] === 0 ? '' : '; '.$result['other_unit'].' linha(s) de ciclos do outro colégio',
        ));
    }

    /**
     * Cada unidade tem a própria base; repetir uma contaria os alunos duas vezes.
     *
     * @return array<string, array<int, mixed>>
     */
    private function sponteRules(?Unidade $unit = null): array
    {
        return [
            'sponte_banco' => [
                'sometimes', 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/',
                Rule::unique('unidades', 'sponte_banco')->ignore($unit?->id),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applySponte(Unidade $unit, array $data): void
    {
        if (! array_key_exists('sponte_banco', $data)) {
            return;
        }

        $unit->forceFill(['sponte_banco' => $data['sponte_banco'] ?: null]);

        if ($unit->isDirty('sponte_banco')) {
            $unit->forceFill(['sponte_sincronizada_em' => null, 'sponte_erro' => null]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function sheetRules(): array
    {
        return [
            'planilha_google' => ['nullable', 'string', 'max:500'],
            'planilha_ciclos' => ['sometimes', 'array'],
            'planilha_ciclos.*' => ['integer', 'distinct', 'exists:ciclos,id'],
        ];
    }

    /**
     * Accepts the spreadsheet link or id; an empty field removes it.
     *
     * @param  array<string, mixed>  $data
     */
    private function applySheet(Unidade $unit, array $data): void
    {
        $this->applySheetLink($unit, $data);
        $this->applySheetCycles($unit, $data);
    }

    /**
     * Duas unidades na mesma planilha não podem importar o mesmo ciclo (D-052).
     *
     * @param  array<string, mixed>  $data
     */
    private function applySheetCycles(Unidade $unit, array $data): void
    {
        if (array_key_exists('planilha_ciclos', $data)) {
            $cycles = array_values(array_map('intval', (array) $data['planilha_ciclos']));
            $unit->forceFill(['planilha_ciclos' => $cycles === [] ? null : $cycles]);
        }

        $cycles = SheetCycles::of($unit);

        if ($unit->planilha_google_id === null || $cycles === []) {
            return;
        }

        $other = Unidade::query()
            ->where('planilha_google_id', $unit->planilha_google_id)
            ->when($unit->exists, fn ($query) => $query->whereKeyNot($unit->id))
            ->get()
            ->first(fn (Unidade $sibling): bool => array_intersect($cycles, SheetCycles::of($sibling)) !== []);

        if ($other !== null) {
            throw ValidationException::withMessages([
                'planilha_ciclos' => "A unidade {$other->nome} usa a mesma planilha e já importa um destes ciclos.",
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applySheetLink(Unidade $unit, array $data): void
    {
        if (! array_key_exists('planilha_google', $data)) {
            return;
        }

        $value = $data['planilha_google'];

        if (! is_string($value) || trim($value) === '') {
            $unit->forceFill(['planilha_google_id' => null]);

            return;
        }

        $fileId = GoogleDriveClient::fileIdFrom($value);

        if ($fileId === null) {
            throw ValidationException::withMessages([
                'planilha_google' => 'Cole o link da planilha do Google (docs.google.com/spreadsheets/d/...).',
            ]);
        }

        $unit->forceFill(['planilha_google_id' => $fileId]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function tokenRules(): array
    {
        return [
            'sellflux_token' => ['nullable', 'string', 'max:4096', 'not_regex:/\s/'],
            'remover_sellflux_token' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * An empty field keeps the current token; removing it takes an explicit
     * choice. A token SellFlux refuses is never saved. If SellFlux can't be
     * reached the token is kept, since that says nothing about the token.
     *
     * @param  array<string, mixed>  $data
     * @return bool false when the token was saved but could not be confirmed
     */
    private function applyToken(Unidade $unit, array $data, User $user): bool
    {
        $token = $data['sellflux_token'] ?? null;
        $confirmed = true;

        if (is_string($token)) {
            $projectId = null;

            try {
                $projectId = (new SellFluxClient($token))->projectId();
            } catch (SellFluxRequestFailed $exception) {
                if ($exception->isAuthenticationFailure()) {
                    throw ValidationException::withMessages([
                        'sellflux_token' => 'A SellFlux recusou este token. Confira se ele foi copiado por inteiro.',
                    ]);
                }

                $confirmed = false;
            }

            $unit->forceFill([
                'sellflux_token' => $token,
                'sellflux_project_id' => $projectId,
            ]);
        } elseif (($data['remover_sellflux_token'] ?? false) && $unit->hasSellfluxToken()) {
            $unit->forceFill([
                'sellflux_token' => null,
                'sellflux_project_id' => null,
            ]);
        } else {
            return true;
        }

        $unit->forceFill([
            'sellflux_token_updated_at' => now(),
            'sellflux_token_updated_by' => $user->id,
        ]);

        return $confirmed;
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function saved(string $message, bool $confirmed): RedirectResponse
    {
        $redirect = back()->with('success', $message);

        return $confirmed ? $redirect : $redirect->with('warning', self::TOKEN_NOT_CONFIRMED);
    }
}

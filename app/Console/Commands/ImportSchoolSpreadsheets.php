<?php

namespace App\Console\Commands;

use App\Models\Unidade;
use App\Support\GoogleSheets\GoogleCredentialsMissing;
use App\Support\GoogleSheets\GoogleDriveClient;
use App\Support\GoogleSheets\GoogleDriveRequestFailed;
use App\Support\LegacyImportReport;
use App\Support\LegacyLeadImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Scheduled on weekdays at 09:00 (D-042). Downloads each unit's Google
 * spreadsheet as a reader and runs it through the manual importer in
 * fill-only mode. Each unit is independent: an error in one never stops the
 * others. Output and logs carry counts only; the full report, which may hold
 * row values, is saved to private storage.
 */
class ImportSchoolSpreadsheets extends Command
{
    public const REPORT_DIRECTORY = 'importacoes-planilhas';

    protected $signature = 'planilhas:importar-leads
        {--unidade= : Só esta unidade}
        {--dry-run : Baixa e processa a planilha, mas não altera nada no sistema}';

    protected $description = 'Importa as planilhas Google dos colégios: cria leads novas e completa campos vazios das existentes';

    public function handle(LegacyLeadImportService $importer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        // Exported spreadsheets can be large for PhpSpreadsheet's default 128M.
        @ini_set('memory_limit', '512M');

        $units = Unidade::query()
            ->where('ativo', true)
            ->whereNotNull('planilha_google_id')
            ->when($this->option('unidade') !== null, fn ($query) => $query->whereKey($this->option('unidade')))
            ->orderBy('id')
            ->get();

        if ($units->isEmpty()) {
            $this->warn('Nenhuma unidade ativa com planilha Google cadastrada.');

            return self::SUCCESS;
        }

        try {
            $drive = GoogleDriveClient::fromConfig();
        } catch (GoogleCredentialsMissing $exception) {
            $this->error($exception->getMessage());
            Log::warning('planilhas:importar-leads', ['situacao' => 'sem credenciais']);

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('Simulação: nada será alterado.');
        }

        $rows = [];
        $failed = false;

        foreach ($units as $unit) {
            [$situation, $result] = $this->importUnit($importer, $drive, $unit, $dryRun);
            $failed = $failed || $situation !== 'ok';

            $counts = $result === null ? [] : [
                'criadas' => $result['created'],
                'completadas' => $result['updated'],
                'vendedores_criados' => $result['sellers_created'],
                'agendamentos_criados' => $result['appointments_created'],
                'visitas_criadas' => $result['visits_created'],
                'linhas_com_erro' => count($result['failed_rows']),
                'valores_preservados' => count($result['raw_value_warnings']),
            ];

            $rows[] = [
                $unit->id,
                $situation,
                $counts['criadas'] ?? 0,
                $counts['completadas'] ?? 0,
                $counts['agendamentos_criados'] ?? 0,
                $counts['visitas_criadas'] ?? 0,
                $counts['linhas_com_erro'] ?? 0,
            ];

            Log::info('planilhas:importar-leads', [
                'unidade_id' => $unit->id,
                'situacao' => $situation,
                'dry_run' => $dryRun,
                ...$counts,
            ]);
        }

        $this->table(
            ['Unidade', 'Situação', $dryRun ? 'Seriam criadas' : 'Leads criadas', 'Leads completadas', 'Agendamentos', 'Visitas', 'Linhas com erro'],
            $rows,
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{0: string, 1: array{created: int, updated: int, sellers_created: int, appointments_created: int, appointments_updated: int, visits_created: int, visits_updated: int, imported_without_date: int, imported_without_contact: int, failed_rows: list<string>, raw_value_warnings: list<string>, unmatched_series: array<string, int>}|null}
     */
    private function importUnit(
        LegacyLeadImportService $importer,
        GoogleDriveClient $drive,
        Unidade $unit,
        bool $dryRun,
    ): array {
        $path = tempnam(sys_get_temp_dir(), 'planilha-');

        if ($path === false) {
            return ['erro: arquivo temporário', null];
        }

        try {
            $drive->downloadSpreadsheet((string) $unit->planilha_google_id, $path);
            $result = $importer->importFile($path, $unit->id, null, fillOnly: true, dryRun: $dryRun);
        } catch (GoogleDriveRequestFailed $exception) {
            $this->line("Unidade {$unit->id}: ".$exception->describe(GoogleDriveClient::serviceAccountEmail()));

            return ['erro: Google HTTP '.($exception->status ?? 'conexão'), null];
        } catch (ValidationException $exception) {
            $this->line("Unidade {$unit->id}: ".collect($exception->errors())->flatten()->first());

            return ['erro: planilha inválida', null];
        } catch (Throwable $exception) {
            report($exception);

            return ['erro: '.class_basename($exception), null];
        } finally {
            @unlink($path);
        }

        if (! $dryRun) {
            $unit->forceFill(['planilha_importada_em' => now()])->save();
        }

        Storage::disk('local')->put(
            self::REPORT_DIRECTORY.'/unidade-'.$unit->id.'-'.now()->format('Ymd-His').($dryRun ? '-simulacao' : '').'.md',
            LegacyImportReport::markdown(
                $result,
                $unit->nome,
                $dryRun ? 'Simulação da importação da planilha Google' : 'Importação automática da planilha Google',
            ),
        );

        return ['ok', $result];
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Unidade;
use App\Models\User;
use App\Support\LegacyImportReport;
use App\Support\LegacyLeadImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LegacyLeadImportController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/legacy-import', [
            'units' => Unidade::query()
                ->where('ativo', true)
                ->orderBy('nome')
                ->get(['id', 'nome']),
        ]);
    }

    public function store(Request $request, LegacyLeadImportService $importer): RedirectResponse
    {
        $data = $request->validate([
            'unidade_id' => ['required', 'integer', Rule::exists('unidades', 'id')->where('ativo', true)],
            'arquivo' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $file = $data['arquivo'] ?? null;
        abort_unless($file instanceof UploadedFile, 422);

        $result = $importer->import(
            $file,
            (int) $data['unidade_id'],
            $user->id,
        );
        $unit = Unidade::query()->findOrFail((int) $data['unidade_id']);
        $report = [
            'filename' => 'relatorio-importacao-historica-'.now()->format('Ymd-His').'.md',
            'markdown' => LegacyImportReport::markdown($result, $unit->nome),
        ];

        $message = sprintf(
            'Importação concluída: %d lead(s) criada(s), %d atualizada(s), %d vendedor(es) criado(s), %d agendamento(s) criado(s)/atualizado(s) e %d visita(s) criada(s)/atualizada(s).',
            $result['created'],
            $result['updated'],
            $result['sellers_created'],
            $result['appointments_created'] + $result['appointments_updated'],
            $result['visits_created'] + $result['visits_updated'],
        );

        if ($result['imported_without_date'] > 0) {
            $message .= " {$result['imported_without_date']} lead(s) importada(s) sem Data.";
        }

        if ($result['imported_without_contact'] > 0) {
            $message .= " {$result['imported_without_contact']} lead(s) importada(s) sem telefone/e-mail; reimportações podem gerar duplicatas.";
        }

        if ($result['unmatched_series'] !== []) {
            $examples = implode(', ', array_slice(array_keys($result['unmatched_series']), 0, 5));
            $message .= ' '.array_sum($result['unmatched_series']).' valor(es) da coluna Turma ficaram sem série correspondente (ex.: '.$examples.').';
        }

        if ($result['raw_value_warnings'] !== []) {
            $message .= ' '.count($result['raw_value_warnings']).' valor(es) inválido(s) ou sem correspondência foram preservados nas observações e detalhados no relatório.';
        }

        $details = array_slice($result['failed_rows'], 0, 10);
        if (count($result['failed_rows']) > count($details)) {
            $details[] = 'Mais '.(count($result['failed_rows']) - count($details)).' linha(s) inválida(s) não exibida(s).';
        }

        if ($details !== []) {
            $message .= "\n".count($result['failed_rows']).' linha(s) ignorada(s) por erro:'."\n".implode("\n", $details);

            return back()->with([
                'import_report' => $report,
                'warning' => $message,
            ]);
        }

        return back()->with([
            'import_report' => $report,
            'success' => $message,
        ]);
    }
}

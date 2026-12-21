<?php

namespace Tests\Feature;

use App\Console\Commands\ImportSchoolSpreadsheets;
use App\Models\Agendamento;
use App\Models\Lead;
use App\Models\LeadHistory;
use App\Models\LeadStatus;
use App\Models\Matricula;
use App\Models\PlanilhaLinha;
use App\Models\PlanilhaSincronizacao;
use App\Models\Serie;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\Visita;
use App\Support\GoogleSheets\GoogleDriveClient;
use App\Support\LegacyLeadImportService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportSchoolSpreadsheetsTest extends TestCase
{
    use RefreshDatabase;

    private const FILE_ID = '1AbCdEfGhIjKlMnOpQrStUvWxYz0123456789';

    private const SERVICE_ACCOUNT = 'importador@liceu-teste.iam.gserviceaccount.com';

    private const HEADERS = [
        'STATUS', 'Data', 'Atendente', 'Canal MKT', 'Canal Contato', 'Nome Responsável',
        'Celular 1 Responsável (Mãe)', 'E-Mail Responsável', 'Nome do Aluno', 'Data Nascimento',
        'Idade', 'Ciclo', 'Turma', 'Turno', 'Data Agendamento', 'Hora Agendada', 'Data Visita',
        'Hora Visita', 'Data Retorno', 'Desconto (%)', 'Celular 2 Responsável (Pai)',
        'Data Matricula', 'Comentário',
    ];

    private Unidade $unit;

    private string $credentialsPath;

    /** @var list<array<string, mixed>> */
    private array $sheetRows = [];

    private string $mimeType = GoogleDriveClient::NATIVE_SHEET;

    private ?int $driveStatus = null;

    private string $modifiedTime = '2026-12-09T10:00:00.000Z';

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Cache::flush();
        Storage::fake('local');
        $this->writeCredentials();
        // Http::fake would also catch the Inertia SSR call.
        config(['services.google_sheets.import_enabled' => true, 'inertia.ssr.enabled' => false]);

        $this->unit = Unidade::query()->create(['nome' => 'Centro']);
        $this->unit->forceFill(['planilha_google_id' => self::FILE_ID])->save();

        Http::fake(function (Request $request) {
            if (str_starts_with($request->url(), 'https://oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'google-token', 'expires_in' => 3600]);
            }

            if ($this->driveStatus !== null) {
                return Http::response(['error' => ['message' => 'File not found']], $this->driveStatus);
            }

            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($path === '/drive/v3/files/'.self::FILE_ID) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return ($query['alt'] ?? null) === 'media'
                    ? Http::response($this->workbookContents())
                    : Http::response(['id' => self::FILE_ID, 'name' => 'Leads Centro', 'mimeType' => $this->mimeType, 'modifiedTime' => $this->modifiedTime]);
            }

            if ($path === '/drive/v3/files/'.self::FILE_ID.'/export') {
                return Http::response($this->workbookContents());
            }

            return Http::response(['error' => ['message' => 'not faked']], 404);
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->credentialsPath);

        parent::tearDown();
    }

    public function test_new_leads_are_created_from_the_google_spreadsheet(): void
    {
        $status = LeadStatus::query()->create(['nome' => 'Em contato']);
        $this->sheetRows = [$this->row()];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $lead = Lead::query()->sole();
        $this->assertSame(LegacyLeadImportService::SOURCE_SHEET, $lead->origem);
        $this->assertSame($status->id, $lead->status_id);
        $this->assertSame('Regina', Vendedor::query()->findOrFail($lead->vendedor_id)->nome);
        $this->assertSame(LegacyLeadImportService::SOURCE_SHEET, Agendamento::query()->sole()->fonte);
        $this->assertSame(LegacyLeadImportService::SOURCE_SHEET, Visita::query()->sole()->fonte);
        $this->assertNotNull($this->unit->refresh()->planilha_importada_em);
        $this->assertCount(1, Storage::disk('local')->files('importacoes-planilhas'));

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/export')
            && str_contains($request->url(), urlencode(GoogleDriveClient::XLSX))
            && $request->header('Authorization')[0] === 'Bearer google-token');
    }

    public function test_existing_leads_only_get_empty_fields_filled_and_comments_appended(): void
    {
        $inSystem = LeadStatus::query()->create(['nome' => 'Matriculado']);
        LeadStatus::query()->create(['nome' => 'Em contato']);
        $seller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Carla', 'ativo' => true]);
        $lead = Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'vendedor_id' => $seller->id,
            'status_id' => $inSystem->id,
            'responsavel' => 'Maria de Souza',
            'telefone' => '11988887777',
            'aluno' => 'Pedro de Souza',
            'canal_mkt' => 'Instagram',
            'observacoes' => 'Anotado no sistema',
        ]);
        $this->sheetRows = [$this->row(['Data Agendamento' => '', 'Data Visita' => ''])];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $lead->refresh();
        $this->assertDatabaseCount('leads', 1);
        $this->assertSame($inSystem->id, $lead->status_id);
        $this->assertSame($seller->id, $lead->vendedor_id);
        $this->assertSame('Instagram', $lead->canal_mkt);
        $this->assertSame('WhatsApp', $lead->canal_contato);
        $this->assertSame("Anotado no sistema\nPrimeiro contato", $lead->observacoes);
        $this->assertSame(1, Vendedor::query()->count());

        $history = LeadHistory::query()->sole();
        $this->assertNull($history->user_id);
        $this->assertContains([
            'field' => 'Origem da alteração',
            'old' => null,
            'new' => LegacyLeadImportService::SHEET_REASON,
        ], $history->changes);

        // A second run with the same sheet changes nothing.
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame(1, LeadHistory::query()->count());
    }

    public function test_appointments_and_visits_already_on_that_day_are_left_alone(): void
    {
        $lead = Lead::query()->create([
            'unidade_id' => $this->unit->id,
            'responsavel' => 'Maria de Souza',
            'telefone' => '11988887777',
            'aluno' => 'Pedro de Souza',
        ]);
        $appointment = Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'data' => '2024-01-05',
            'horario' => '15:00:00',
            'responsavel' => 'Maria de Souza',
            'status' => 'Agendado',
            'fonte' => 'Painel',
        ]);
        $this->sheetRows = [$this->row(['Data Visita' => ''])];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertSame(1, Agendamento::query()->count());
        $appointment->refresh();
        $this->assertSame('15:00:00', $appointment->horario);
        $this->assertSame('Painel', $appointment->fonte);
        $this->assertSame('Agendado', $appointment->status);
    }

    public function test_manual_import_after_the_daily_one_duplicates_nothing(): void
    {
        $this->sheetRows = [$this->row()];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'manual-');
        file_put_contents($path, $this->workbookContents());

        app(LegacyLeadImportService::class)->importFile($path, $this->unit->id);
        @unlink($path);

        $this->assertSame(LegacyLeadImportService::SOURCE_SHEET, Agendamento::query()->sole()->fonte);
        $this->assertSame(LegacyLeadImportService::SOURCE_SHEET, Visita::query()->sole()->fonte);
    }

    public function test_a_new_date_in_the_sheet_moves_the_same_appointment(): void
    {
        $open = ['Data Visita' => '', 'Data Agendamento' => '2099-03-02', 'Hora Agendada' => '09:00'];
        $this->import($this->row($open));

        $this->import($this->row([...$open, 'Data Agendamento' => '2099-03-09', 'Hora Agendada' => '16:00']));

        $appointment = Agendamento::query()->sole();
        $this->assertSame('2099-03-09', $appointment->data->toDateString());
        $this->assertSame('16:00:00', $appointment->horario);
        $this->assertSame('Agendado', $appointment->status);
        $this->assertSame(0, Visita::query()->count());
    }

    public function test_the_visit_date_closes_the_same_appointment_once(): void
    {
        $this->import($this->row(['Data Visita' => '']));

        $this->import($this->row());
        $this->import($this->row());

        $appointment = Agendamento::query()->sole();
        $this->assertSame('Compareceu', $appointment->status);
        $this->assertSame(Visita::query()->sole()->id, $appointment->visita_id);
    }

    public function test_the_sheet_overrides_the_date_scheduled_in_the_system(): void
    {
        $this->import($this->row(['Data Agendamento' => '', 'Data Visita' => '']));
        $appointment = Agendamento::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => Lead::query()->sole()->id,
            'data' => '2099-03-02',
            'horario' => '15:00:00',
            'responsavel' => 'Maria de Souza',
            'status' => 'Agendado',
        ]);

        $this->import($this->row(['Data Agendamento' => '2099-03-04', 'Data Visita' => '']));

        $this->assertSame(1, Agendamento::query()->count());
        $appointment->refresh();
        $this->assertSame('2099-03-04', $appointment->data->toDateString());
        // Sem hora na planilha, a do sistema fica.
        $this->assertSame('15:00:00', $appointment->horario);
    }

    public function test_a_no_show_is_only_reopened_when_the_sheet_changes_the_date(): void
    {
        $row = $this->row(['Data Visita' => '']);
        $this->import($row);
        Agendamento::query()->sole()->update(['status' => 'Não compareceu']);

        $this->import($row);
        $this->assertSame('Não compareceu', Agendamento::query()->sole()->status);

        $this->import($this->row(['Data Visita' => '', 'Data Agendamento' => '2099-03-02']));
        $this->assertSame('Agendado', Agendamento::query()->sole()->status);
    }

    public function test_a_return_after_the_visit_opens_one_new_appointment(): void
    {
        $this->import($this->row());

        // A planilha ainda guarda a visita antiga ao marcar o retorno.
        $return = $this->row(['Data Agendamento' => '2099-03-02']);
        $this->import($return);
        $this->import($return);

        $this->assertSame(['Compareceu', 'Agendado'], Agendamento::query()->orderBy('data')->pluck('status')->all());
        $this->assertSame(1, Visita::query()->count());
    }

    public function test_a_visit_dated_ahead_has_not_happened(): void
    {
        $this->import($this->row(['Data Agendamento' => '2099-03-02', 'Data Visita' => '2099-03-02']));

        $this->assertSame('Agendado', Agendamento::query()->sole()->status);
        $this->assertSame(0, Visita::query()->count());
    }

    public function test_a_completed_student_name_is_the_same_lead_but_a_sibling_is_not(): void
    {
        $this->import($this->row(['Nome do Aluno' => '']));
        $this->import($this->row(['Nome do Aluno' => 'Pedro']));
        $this->import($this->row(['Nome do Aluno' => 'Pedro de Souza']));

        $this->assertSame(1, Lead::query()->count());
        $this->assertSame(1, Agendamento::query()->count());

        $this->import($this->row(['Nome do Aluno' => 'Paulo de Souza']));

        $this->assertSame(2, Lead::query()->count());
        $this->assertSame(2, Agendamento::query()->count());
    }

    public function test_short_dates_are_read_day_first(): void
    {
        $this->import($this->row(['Data Agendamento' => '05/12/99', 'Data Visita' => '']));
        $this->assertSame('2099-12-05', Agendamento::query()->sole()->data->toDateString());

        $this->import($this->row(['Data Agendamento' => '07/12', 'Data Visita' => '']));
        $this->assertSame('2099-12-05', Agendamento::query()->sole()->data->toDateString());
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->sheetRows = [$this->row()];

        $this->artisan('planilhas:importar-leads', ['--dry-run' => true])
            ->expectsOutputToContain('Simulação')
            ->assertSuccessful();

        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('vendedores', 0);
        $this->assertNull($this->unit->refresh()->planilha_importada_em);
    }

    public function test_uploaded_excel_files_are_downloaded_instead_of_exported(): void
    {
        $this->mimeType = GoogleDriveClient::XLSX;
        $this->sheetRows = [$this->row()];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertDatabaseCount('leads', 1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'alt=media'));
    }

    public function test_a_sheet_not_shared_with_the_service_account_fails_without_stopping_other_units(): void
    {
        $this->driveStatus = 404;

        $this->artisan('planilhas:importar-leads')
            ->expectsOutputToContain(self::SERVICE_ACCOUNT)
            ->assertFailed();

        $this->assertDatabaseCount('leads', 0);
    }

    public function test_the_sheet_attendant_replaces_the_seller_until_the_lead_reaches_enrollment(): void
    {
        LeadStatus::query()->create(['nome' => 'Em contato']);
        $this->import($this->row());
        $lead = Lead::query()->sole();
        $regina = Vendedor::query()->where('nome', 'Regina')->firstOrFail();
        $this->assertSame($regina->id, $lead->vendedor_id);

        // Repassada na planilha: lead, agendamento e visita acompanham.
        $this->import($this->row(['Atendente' => 'Carla']));
        $carla = Vendedor::query()->where('nome', 'Carla')->firstOrFail();
        $this->assertSame($carla->id, $lead->refresh()->vendedor_id);
        $this->assertSame($carla->id, Agendamento::query()->sole()->vendedor_id);
        $this->assertSame($carla->id, Visita::query()->sole()->vendedor_id);

        // Célula vazia não tira o vendedor.
        $this->import($this->row(['Atendente' => '']));
        $this->assertSame($carla->id, $lead->refresh()->vendedor_id);

        // Matriculou: o atendente não muda mais.
        $visit = Visita::query()->sole();
        Matricula::query()->create([
            'unidade_id' => $this->unit->id,
            'lead_id' => $lead->id,
            'visita_id' => $visit->id,
            'data' => now(),
            'status' => 'Ativa',
        ]);
        $this->import($this->row(['Atendente' => 'Regina']));
        $this->assertSame($carla->id, $lead->refresh()->vendedor_id);
        $this->assertSame($carla->id, Visita::query()->sole()->vendedor_id);
        $this->assertSame(1, Vendedor::query()->where('nome', 'Regina')->count());
    }

    public function test_a_manual_agenda_seller_is_kept_when_the_lead_changes_attendant(): void
    {
        LeadStatus::query()->create(['nome' => 'Em contato']);
        $this->import($this->row(['Data Visita' => '']));
        $manual = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Dora', 'ativo' => true]);
        Agendamento::query()->sole()->update(['vendedor_id' => $manual->id]);

        $this->import($this->row(['Data Visita' => '', 'Atendente' => 'Carla']));

        $this->assertSame($manual->id, Agendamento::query()->sole()->vendedor_id);
        $this->assertSame('Carla', Vendedor::query()->findOrFail(Lead::query()->sole()->vendedor_id)->nome);
    }

    public function test_missing_credentials_stop_the_command(): void
    {
        config(['services.google_sheets.credentials' => storage_path('nao-existe.json')]);

        $this->artisan('planilhas:importar-leads')
            ->expectsOutputToContain('GOOGLE_SHEETS_CREDENTIALS')
            ->assertFailed();
    }

    public function test_the_import_runs_every_fifteen_minutes_for_changes_and_fully_on_weekdays_at_nine(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'planilhas:importar-leads'))
            ->keyBy(fn ($event): string => str_contains((string) $event->command, '--somente-alteradas') ? 'frequente' : 'diaria');

        $this->assertSame('0 9 * * 1-5', $events['diaria']->expression);
        $this->assertSame('*/15 * * * *', $events['frequente']->expression);
        $this->assertSame('America/Sao_Paulo', $events['frequente']->timezone);
    }

    public function test_the_frequent_run_skips_an_unchanged_spreadsheet_and_reads_it_again_when_it_changes(): void
    {
        $this->sheetRows = [$this->row()];

        $this->artisan('planilhas:importar-leads --somente-alteradas')->assertSuccessful();
        $this->assertSame(1, Lead::query()->count());
        $this->assertSame(1, PlanilhaSincronizacao::query()->count());

        // Nada mudou na planilha: não baixa nem registra nova sincronização.
        $lead = Lead::query()->sole();
        $lead->update(['responsavel' => 'Editada no sistema']);
        $this->artisan('planilhas:importar-leads --somente-alteradas')->assertSuccessful();
        $this->assertSame(1, PlanilhaSincronizacao::query()->count());
        $this->assertSame('Editada no sistema', $lead->refresh()->responsavel);

        // A planilha mudou: a rodada lê de novo.
        $this->modifiedTime = '2026-12-09T10:20:00.000Z';
        $this->sheetRows = [$this->row(), $this->row(['Nome do Aluno' => 'Outro Aluno', 'Nome Responsável' => 'Ana Lima', 'Celular 1 Responsável (Mãe)' => '11977776666'])];
        $this->artisan('planilhas:importar-leads --somente-alteradas')->assertSuccessful();
        $this->assertSame(2, PlanilhaSincronizacao::query()->count());
        $this->assertSame(2, Lead::query()->count());

        // A rodada completa (sem a opção) lê mesmo sem mudança.
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame(3, PlanilhaSincronizacao::query()->count());
    }

    public function test_a_unit_already_being_synced_is_not_read_twice(): void
    {
        $this->sheetRows = [$this->row()];
        $lock = Cache::lock('planilha-sync:'.$this->unit->id, 60);
        $this->assertTrue($lock->get());

        $this->artisan('planilhas:importar-leads')->assertExitCode(ImportSchoolSpreadsheets::BUSY);
        $this->assertSame(0, Lead::query()->count());

        $lock->release();
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_manager_syncs_a_unit_now_but_attendant_and_other_units_are_refused(): void
    {
        $gestor = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $gestor->unidades()->attach($this->unit->id);
        $atendimento = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $atendimento->unidades()->attach($this->unit->id);
        $this->sheetRows = [$this->row()];

        $this->actingAs($atendimento)
            ->post(route('planilha.sincronizar'), ['unidade_id' => $this->unit->id])
            ->assertForbidden();

        $this->actingAs($gestor)
            ->post(route('planilha.sincronizar'), ['unidade_id' => $this->unit->id])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(1, Lead::query()->count());

        $outra = Unidade::query()->create(['nome' => 'Outra']);
        $outra->forceFill(['planilha_google_id' => self::FILE_ID])->save();
        $this->actingAs($gestor)
            ->post(route('planilha.sincronizar'), ['unidade_id' => $outra->id])
            ->assertNotFound();
    }

    public function test_master_saves_the_sheet_link_and_tests_it(): void
    {
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $other = Unidade::query()->create(['nome' => 'Norte']);
        $this->sheetRows = [$this->row()];

        $this->actingAs($master)
            ->put(route('admin.units.update', $other), [
                'nome' => 'Norte',
                'planilha_google' => 'https://docs.google.com/spreadsheets/d/'.self::FILE_ID.'/edit#gid=0',
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame(self::FILE_ID, $other->refresh()->planilha_google_id);

        $this->actingAs($master)
            ->put(route('admin.units.update', $other), ['nome' => 'Norte', 'planilha_google' => 'qualquer coisa'])
            ->assertSessionHasErrors('planilha_google');

        $this->actingAs($master)
            ->post(route('admin.units.planilha-test', $other))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 lead(s) seriam criadas'));
        $this->assertDatabaseCount('leads', 0);

        $this->actingAs($master)
            ->get(route('admin.units.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('googleServiceAccount', self::SERVICE_ACCOUNT)
                ->where('units.1.planilha_url', 'https://docs.google.com/spreadsheets/d/'.self::FILE_ID));

        $this->actingAs($master)
            ->put(route('admin.units.update', $other), ['nome' => 'Norte', 'planilha_google' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($other->refresh()->planilha_google_id);
    }

    public function test_rows_without_phone_or_email_are_skipped_so_daily_runs_do_not_duplicate(): void
    {
        $this->sheetRows = [
            $this->row(['Celular 1 Responsável (Mãe)' => '', 'Nome do Aluno' => 'Sem Contato']),
            $this->row(),
        ];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertSame(['Pedro de Souza'], Lead::query()->pluck('aluno')->all());
        $report = Storage::disk('local')->get(Storage::disk('local')->files('importacoes-planilhas')[0]);
        $this->assertStringContainsString('Linha 2: sem telefone e sem e-mail', (string) $report);
    }

    public function test_rows_left_out_are_stored_and_shown_to_the_units_team(): void
    {
        $this->sheetRows = [
            $this->row(['Celular 1 Responsável (Mãe)' => '', 'Nome do Aluno' => 'Sem Contato', 'Nome Responsável' => 'Ana']),
            $this->row(),
        ];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $sync = PlanilhaSincronizacao::query()->sole();
        $this->assertSame($this->unit->id, $sync->unidade_id);
        $this->assertSame(PlanilhaSincronizacao::SITUACAO_OK, $sync->situacao);
        $this->assertSame(1, $sync->criadas);
        $this->assertCount(1, $sync->linhas_irregulares);
        $this->assertSame(2, $sync->linhas_irregulares[0]['linha']);
        $this->assertSame('Sem Contato', $sync->linhas_irregulares[0]['aluno']);
        $this->assertSame('Atendendo', $sync->linhas_irregulares[0]['status']);
        $this->assertStringStartsWith('Sem telefone e sem e-mail', $sync->linhas_irregulares[0]['motivo']);

        $other = Unidade::query()->create(['nome' => 'Norte']);
        $other->forceFill(['planilha_google_id' => 'outra-planilha'])->save();
        PlanilhaSincronizacao::query()->create([
            'unidade_id' => $other->id,
            'executada_em' => now(),
            'situacao' => PlanilhaSincronizacao::SITUACAO_OK,
            'linhas_irregulares' => [['linha' => 9, 'motivo' => 'Outra unidade', 'responsavel' => null, 'aluno' => 'Oculto', 'telefone' => null]],
        ]);

        $seller = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $seller->unidades()->attach($this->unit);

        $this->actingAs($seller)->get('/planilha/pendencias')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('planilha/pendencias')
                ->has('syncs', 1)
                ->where('syncs.0.unidade', 'Centro')
                ->where('syncs.0.sincronizacao.linhas.0.aluno', 'Sem Contato'));

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MASTER]))->get('/planilha/pendencias')
            ->assertInertia(fn (Assert $page) => $page->has('syncs', 2));
    }

    public function test_pending_rows_pdf_lists_student_row_and_problem_for_master_and_manager_only(): void
    {
        $this->sheetRows = [
            $this->row(['Celular 1 Responsável (Mãe)' => '', 'Nome do Aluno' => 'Joana Sem Contato', 'Nome Responsável' => 'Ana']),
            $this->row(),
        ];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $other = Unidade::query()->create(['nome' => 'Norte']);
        $other->forceFill(['planilha_google_id' => 'outra-planilha'])->save();
        PlanilhaSincronizacao::query()->create([
            'unidade_id' => $other->id,
            'executada_em' => now(),
            'situacao' => PlanilhaSincronizacao::SITUACAO_OK,
            'linhas_irregulares' => [['linha' => 9, 'motivo' => 'Outra unidade', 'responsavel' => null, 'aluno' => 'Aluno Norte', 'telefone' => null]],
        ]);

        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->unit);

        $response = $this->actingAs($manager)->get('/planilha/pendencias/pdf')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('Joana Sem Contato', $pdf);
        $this->assertStringContainsString('Sem telefone e sem e-mail', $pdf);
        $this->assertStringNotContainsString('Aluno Norte', $pdf);

        $all = $this->actingAs(User::factory()->create(['role' => User::ROLE_MASTER]))->get('/planilha/pendencias/pdf')
            ->assertOk();
        $this->assertStringContainsString('Aluno Norte', (string) $all->getContent());
        $this->assertStringContainsString('Joana Sem Contato', (string) $all->getContent());

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MASTER]))
            ->get('/planilha/pendencias/pdf?unidade_id='.$other->id)
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="pendencias_planilha_atendimento_norte_'.now()->format('Y-m-d').'.pdf"');

        $seller = User::factory()->create(['role' => User::ROLE_ATENDIMENTO]);
        $seller->unidades()->attach($this->unit);
        $this->actingAs($seller)->get('/planilha/pendencias/pdf')->assertForbidden();
        $this->actingAs($manager)->get('/planilha/pendencias/pdf?unidade_id='.$other->id)->assertStatus(404);
    }

    public function test_pending_rows_pdf_without_pending_rows_says_so(): void
    {
        $this->sheetRows = [$this->row()];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_MASTER]))->get('/planilha/pendencias/pdf')
            ->assertOk()
            ->assertSee('Nenhuma pend', false);
    }

    public function test_a_unit_whose_sheet_could_not_be_downloaded_is_recorded_as_an_error(): void
    {
        $this->driveStatus = 404;

        $this->artisan('planilhas:importar-leads')->assertFailed();

        $sync = PlanilhaSincronizacao::query()->sole();
        $this->assertSame(PlanilhaSincronizacao::SITUACAO_ERRO, $sync->situacao);
        $this->assertStringContainsString('não pôde ser baixada', (string) $sync->erro);
        $this->assertSame([], $sync->linhas_irregulares);
    }

    public function test_dry_runs_are_not_recorded_and_old_records_are_pruned(): void
    {
        PlanilhaSincronizacao::query()->create([
            'unidade_id' => $this->unit->id,
            'executada_em' => now()->subDays(PlanilhaSincronizacao::DIAS_HISTORICO + 1),
            'situacao' => PlanilhaSincronizacao::SITUACAO_OK,
            'linhas_irregulares' => [],
        ]);
        $this->sheetRows = [$this->row()];

        $this->artisan('planilhas:importar-leads', ['--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('planilha_sincronizacoes', 1);

        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame(1, PlanilhaSincronizacao::query()->count());
        $this->assertTrue(PlanilhaSincronizacao::query()->sole()->executada_em->isToday());
    }

    public function test_grade_variants_written_by_schools_are_matched(): void
    {
        $sixth = Serie::query()->create(['nome' => '6 ano']);
        $fourth = Serie::query()->create(['nome' => '4 ano']);
        $fifth = Serie::query()->create(['nome' => '5 ano']);
        $firstHigh = Serie::query()->create(['nome' => '1 Série']);
        $thirdHigh = Serie::query()->create(['nome' => '3 Série']);
        $expected = [
            '6 ºano' => $sixth->id,
            '4º' => $fourth->id,
            '5° A' => $fifth->id,
            '1º EM' => $firstHigh->id,
            '3°EM' => $thirdHigh->id,
            '3 anos' => null,
            'Pré' => null,
        ];

        foreach (array_keys($expected) as $index => $grade) {
            $this->sheetRows[] = $this->row([
                'Turma' => $grade,
                'Nome do Aluno' => "Aluno {$index}",
                'Celular 1 Responsável (Mãe)' => '1198888'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
            ]);
        }

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        foreach (array_values($expected) as $index => $serieId) {
            $this->assertSame($serieId, Lead::query()->where('aluno', "Aluno {$index}")->value('serie_id'));
        }
    }

    public function test_a_row_the_database_refuses_is_skipped_without_stopping_the_import(): void
    {
        Visita::creating(function (Visita $visit): void {
            if ($visit->aluno === 'Linha Quebrada') {
                throw new QueryException('mysql', 'insert into visitas', [], new \PDOException('Data too long for column telefone'));
            }
        });
        $this->sheetRows = [
            $this->row(['Nome do Aluno' => 'Linha Quebrada', 'Atendente' => 'Nova Vendedora']),
            $this->row(['Celular 1 Responsável (Mãe)' => '11977776666']),
        ];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertSame(['Pedro de Souza'], Lead::query()->pluck('aluno')->all());
        $this->assertSame(['Regina'], Vendedor::query()->pluck('nome')->all());
        $this->assertSame(1, Agendamento::query()->count());
        $report = (string) Storage::disk('local')->get(Storage::disk('local')->files('importacoes-planilhas')[0]);
        $this->assertStringContainsString('Linha 2: o banco recusou um dos valores', $report);
        $this->assertStringNotContainsString('Linha Quebrada', $report);
    }

    public function test_a_too_long_value_names_the_sheet_column_and_an_unwritable_log_does_not_stop_the_import(): void
    {
        Lead::creating(function (Lead $lead): void {
            if ($lead->aluno === 'Comentário na coluna errada') {
                // Like MySQL's PDOException: string SQLSTATE code (the constructor only takes ints).
                $pdo = new class("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'aluno' at row 1") extends \PDOException
                {
                    public function __construct(string $message)
                    {
                        $this->message = $message;
                        $this->code = '22001';
                    }
                };
                throw new QueryException('mysql', 'insert into leads', [], $pdo);
            }
        });
        // Simulates laravel.log owned by root: any attempt to log throws.
        $this->app->instance(ExceptionHandler::class, new class($this->app) extends Handler
        {
            public function report(\Throwable $e): void
            {
                throw new \UnexpectedValueException('laravel.log could not be opened in append mode');
            }
        });
        $this->sheetRows = [
            $this->row(['Nome do Aluno' => 'Comentário na coluna errada']),
            $this->row(['Celular 1 Responsável (Mãe)' => '11977776666']),
        ];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertSame(['Pedro de Souza'], Lead::query()->pluck('aluno')->all());
        $linhas = PlanilhaSincronizacao::query()->sole()->linhas_irregulares;
        $this->assertCount(1, $linhas);
        $this->assertStringStartsWith('O campo "Nome do Aluno" está maior do que o permitido', $linhas[0]['motivo']);
    }

    public function test_an_unexpected_error_in_the_sheet_test_shows_a_message_instead_of_a_500(): void
    {
        $master = User::factory()->create(['role' => User::ROLE_MASTER]);
        $this->mock(LegacyLeadImportService::class)
            ->shouldReceive('importFile')
            ->andThrow(new \RuntimeException('falha inesperada'));

        $this->actingAs($master)
            ->post(route('admin.units.planilha-test', $this->unit))
            ->assertRedirect()
            ->assertSessionHas('warning', fn (string $message): bool => str_contains($message, 'a simulação falhou (RuntimeException)'));
    }

    public function test_file_ids_are_read_from_links_or_bare_ids(): void
    {
        $this->assertSame(self::FILE_ID, GoogleDriveClient::fileIdFrom('https://docs.google.com/spreadsheets/d/'.self::FILE_ID.'/edit?usp=sharing'));
        $this->assertSame(self::FILE_ID, GoogleDriveClient::fileIdFrom('https://drive.google.com/open?id='.self::FILE_ID));
        $this->assertSame(self::FILE_ID, GoogleDriveClient::fileIdFrom(self::FILE_ID));
        $this->assertNull(GoogleDriveClient::fileIdFrom('planilha do centro'));
    }

    private function writeCredentials(): void
    {
        // On Windows (XAMPP) OpenSSL only generates keys with an explicit config file.
        $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        foreach ([getenv('OPENSSL_CONF'), dirname(PHP_BINARY).'/extras/ssl/openssl.cnf'] as $config) {
            if (is_string($config) && is_file($config)) {
                $options['config'] = $config;
                break;
            }
        }

        $key = openssl_pkey_new($options);
        $this->assertNotFalse($key);
        openssl_pkey_export($key, $privateKey, null, $options);

        $path = tempnam(sys_get_temp_dir(), 'google-sa-');
        $this->assertNotFalse($path);
        $this->credentialsPath = $path;
        file_put_contents($path, (string) json_encode([
            'type' => 'service_account',
            'client_email' => self::SERVICE_ACCOUNT,
            'private_key' => $privateKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['services.google_sheets.credentials' => $path]);
    }

    public function test_enrollments_marked_on_the_sheet_are_counted_once_per_student(): void
    {
        LeadStatus::query()->create(['nome' => 'Matriculado']);
        LeadStatus::query()->create(['nome' => 'Em contato']);
        $enrolled = ['STATUS' => 'Matriculado', 'Data Matricula' => '2024-02-10'];
        $this->sheetRows = [
            $this->row($enrolled),
            $this->row($enrolled),
            // Sem contato a lead não é importada, mas a matrícula está na planilha.
            $this->row([...$enrolled, 'Nome do Aluno' => 'Ana', 'Celular 1 Responsável (Mãe)' => '', 'Data Matricula' => '2024-03-05']),
            $this->row(['Nome do Aluno' => 'Caio']),
        ];

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $unit = $this->unit->id;
        $this->assertSame([$unit => 2], Unidade::enrollmentsOnSheet([$unit], null, '2024-12-31'));
        $this->assertSame([$unit => 1], Unidade::enrollmentsOnSheet([$unit], '2024-03-01', '2024-12-31'));
    }

    public function test_sheet_enrollment_date_is_updated_on_every_sync_but_empty_cell_keeps_it(): void
    {
        LeadStatus::query()->create(['nome' => 'Matriculado']);
        $enrolled = ['STATUS' => 'Matriculado', 'Data Matricula' => '2024-02-10'];

        $this->import($this->row($enrolled));
        $lead = Lead::query()->firstOrFail();
        $this->assertSame('2024-02-10', $lead->data_matricula->toDateString());

        $this->import($this->row([...$enrolled, 'Data Matricula' => '2024-02-20']));
        $this->assertSame('2024-02-20', $lead->fresh()->data_matricula->toDateString());

        $this->import($this->row([...$enrolled, 'Data Matricula' => '']));
        $this->assertSame('2024-02-20', $lead->fresh()->data_matricula->toDateString());
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_sheet_status_enrolled_promotes_existing_lead_but_never_demotes(): void
    {
        $enrolled = LeadStatus::query()->create(['nome' => 'Matriculado']);
        $attending = LeadStatus::query()->create(['nome' => 'Em contato']);

        $this->import($this->row(['STATUS' => 'Atendendo']));
        $lead = Lead::query()->firstOrFail();
        $this->assertSame($attending->id, $lead->status_id);

        $this->import($this->row(['STATUS' => 'Matriculado', 'Data Matricula' => '2024-02-10']));
        $this->assertSame($enrolled->id, $lead->fresh()->status_id);

        $this->import($this->row(['STATUS' => 'Atendendo']));
        $this->assertSame($enrolled->id, $lead->fresh()->status_id);
        $this->assertSame(1, Lead::query()->count());
    }

    public function test_successful_sync_replaces_the_sheet_snapshot_with_every_row_read(): void
    {
        LeadStatus::query()->create(['nome' => 'Em contato']);
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(10, 0));
        $this->sheetRows = [
            $this->row(['Data' => '2026-11-20', 'Data Visita' => '2026-12-08', 'STATUS' => 'Agendado']),
            // Barrada na importação (sem contato), mas está na planilha.
            $this->row(['Nome do Aluno' => 'Ana', 'Celular 1 Responsável (Mãe)' => '', 'Data Visita' => '2026-12-08', 'Atendente' => '']),
        ];

        $this->artisan('planilhas:importar-leads --dry-run')->assertSuccessful();
        $this->assertSame(0, PlanilhaLinha::query()->count());

        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $rows = PlanilhaLinha::query()->orderBy('linha')->get();
        $this->assertSame([2, 3], $rows->pluck('linha')->all());
        $this->assertSame('11988887777', $rows[0]->contato);
        $this->assertSame('2026-11-20', $rows[0]->data_contato?->toDateString());
        $this->assertSame('2026-12-08', $rows[0]->data_visita?->toDateString());
        $this->assertSame('Agendado', $rows[0]->status);
        $this->assertSame('Regina', Vendedor::query()->findOrFail($rows[0]->vendedor_id)->nome);
        $this->assertNull($rows[1]->contato);
        $this->assertNull($rows[1]->vendedor_id);
        $this->assertSame('2026-12-09 10:00:00', $rows[0]->visita_vista_em?->toDateTimeString());

        // Na leitura seguinte, a visita mantém quando foi vista; a apagada some.
        $this->travelTo(now()->addHours(3));
        $this->sheetRows = [$this->row(['Data' => '2026-11-20', 'Data Visita' => '2026-12-08', 'STATUS' => 'Agendado'])];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();

        $this->assertSame(1, PlanilhaLinha::query()->count());
        $this->assertSame('2026-12-09 10:00:00', PlanilhaLinha::query()->sole()->visita_vista_em?->toDateTimeString());

        // Data corrigida: é outra visita, vista agora.
        $this->sheetRows = [$this->row(['Data' => '2026-11-20', 'Data Visita' => '2026-12-10'])];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame('2026-12-09 13:00:00', PlanilhaLinha::query()->sole()->visita_vista_em?->toDateTimeString());
    }

    public function test_failed_download_keeps_the_previous_snapshot(): void
    {
        $this->sheetRows = [$this->row(['Data Visita' => '2024-01-05'])];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
        $this->assertSame(1, PlanilhaLinha::query()->count());

        $this->driveStatus = 404;
        $this->artisan('planilhas:importar-leads')->assertFailed();
        $this->assertSame(1, PlanilhaLinha::query()->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function row(array $overrides = []): array
    {
        return array_replace(array_fill_keys(self::HEADERS, ''), [
            'STATUS' => 'Atendendo',
            'Data' => '2024-01-02',
            'Atendente' => 'Regina',
            'Canal MKT' => 'Google',
            'Canal Contato' => 'WhatsApp',
            'Nome Responsável' => 'Maria de Souza',
            'Celular 1 Responsável (Mãe)' => '11988887777',
            'Nome do Aluno' => 'Pedro de Souza',
            'Data Agendamento' => '2024-01-05',
            'Data Visita' => '2024-01-05',
            'Comentário' => 'Primeiro contato',
        ], $overrides);
    }

    /** @param  array<string, mixed>  $row */
    private function import(array $row): void
    {
        $this->sheetRows = [$row];
        $this->artisan('planilhas:importar-leads')->assertSuccessful();
    }

    private function workbookContents(): string
    {
        $spreadsheet = new Spreadsheet;
        // Exports may open on another tab: the data sheet is the second one.
        $spreadsheet->getActiveSheet()->setTitle('Resumo')->setCellValue('A1', 'Painel');
        $sheet = $spreadsheet->createSheet()->setTitle('Leads');

        foreach (self::HEADERS as $index => $header) {
            $sheet->setCellValue([$index + 1, 1], $header);
        }

        foreach ($this->sheetRows as $rowIndex => $row) {
            foreach (self::HEADERS as $columnIndex => $header) {
                $sheet->setCellValue([$columnIndex + 1, $rowIndex + 2], $row[$header] ?? '');
            }
        }

        $spreadsheet->setActiveSheetIndex(0);
        $path = (string) tempnam(sys_get_temp_dir(), 'sheet-');

        try {
            (new Xlsx($spreadsheet))->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
            $spreadsheet->disconnectWorksheets();
        }
    }
}

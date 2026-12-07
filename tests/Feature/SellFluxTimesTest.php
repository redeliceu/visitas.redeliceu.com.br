<?php

namespace Tests\Feature;

use App\Models\SellfluxAtendente;
use App\Models\SellfluxAtendimento;
use App\Models\Unidade;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SellFluxTimesTest extends TestCase
{
    use RefreshDatabase;

    private Unidade $unit;

    protected function setUp(): void
    {
        parent::setUp();

        // Quarta-feira, 15h de Brasília.
        $this->travelTo(CarbonImmutable::parse('2026-12-09 18:00:00'));
        $this->unit = Unidade::query()->create(['nome' => 'Unidade Norte']);
        $this->unit->forceFill(['sellflux_token' => 'token-de-teste'])->save();
        Http::preventStrayRequests();
    }

    public function test_business_hours_skip_nights_and_weekends(): void
    {
        $at = fn (string $date): int => CarbonImmutable::parse($date, 'America/Sao_Paulo')->getTimestamp();

        $this->assertSame(600, BusinessHours::secondsBetween($at('2026-12-07 09:00'), $at('2026-12-07 09:10')));
        // Sexta 17h50 até segunda 08h05: 10 + 5 minutos.
        $this->assertSame(900, BusinessHours::secondsBetween($at('2026-12-04 17:50'), $at('2026-12-07 08:05')));
        $this->assertSame(0, BusinessHours::secondsBetween($at('2026-12-07 20:00'), $at('2026-12-07 20:30')));
    }

    public function test_collector_keeps_only_ids_and_times_and_ignores_bots_and_notes(): void
    {
        $this->fakeSellFlux();

        $this->artisan('sellflux:collect-times')->assertSuccessful();

        $attendance = SellfluxAtendimento::query()->sole();
        $this->assertSame(501, $attendance->attendance_id);
        $this->assertSame('77', $attendance->sellflux_user_id);
        $this->assertTrue($attendance->concluido);
        // Robô e envio com erro não contam: a primeira pessoa respondeu 12h10.
        $this->assertSame('2026-12-07 12:00:00', $attendance->perguntado_em?->toDateTimeString());
        $this->assertSame('2026-12-07 12:10:00', $attendance->respondido_em?->toDateTimeString());

        $stored = (string) json_encode($attendance->getAttributes());
        $this->assertStringNotContainsString('segredo', $stored);
        $this->assertStringNotContainsString('5511999990000', $stored);

        // Já respondido: não consulta as mensagens de novo.
        $this->artisan('sellflux:collect-times')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertSame(1, SellfluxAtendimento::query()->count());
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->fakeSellFlux();

        $this->artisan('sellflux:collect-times', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, SellfluxAtendimento::query()->count());
        $this->assertSame(0, SellfluxAtendente::query()->count());
    }

    public function test_manager_panel_shows_first_reply_speed_per_seller(): void
    {
        $this->fakeSellFlux();
        $this->artisan('sellflux:collect-times')->assertSuccessful();

        $seller = Vendedor::query()->create(['unidade_id' => $this->unit->id, 'nome' => 'Vendedora']);
        SellfluxAtendente::query()->where('sellflux_user_id', '77')->sole()
            ->update(['vendedor_id' => $seller->id, 'situacao' => SellfluxAtendente::ASSOCIADO]);
        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->unit);

        $this->actingAs($manager)->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('times.atendimentos', 1)
                ->where('team.0.resposta', ['segundos' => 600, 'total' => 1])
                ->where('times.total', ['segundos' => 600, 'total' => 1]));
    }

    public function test_reply_speed_uses_at_least_seven_days(): void
    {
        // A página pode tentar o SSR do Vite; nenhuma chamada sai de verdade.
        $this->fakeSellFlux();

        // Quarta 09/12: a semana começou na segunda, a amostra volta até 03/12.
        foreach ([1 => '2026-12-03 12:00:00', 2 => '2026-12-02 12:00:00'] as $id => $openedAt) {
            SellfluxAtendimento::query()->create([
                'unidade_id' => $this->unit->id,
                'attendance_id' => $id,
                'aberto_em' => $openedAt,
                'perguntado_em' => $openedAt,
                'respondido_em' => CarbonImmutable::parse($openedAt)->addMinutes(5),
                'concluido' => true,
                'consultado_em' => now(),
            ]);
        }

        $manager = User::factory()->create(['role' => User::ROLE_GESTOR]);
        $manager->unidades()->attach($this->unit);

        $this->actingAs($manager)->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('times.desde', '2026-12-03')
                ->where('times.ate', '2026-12-09')
                ->where('times.atendimentos', 1));
    }

    private function fakeSellFlux(): void
    {
        $chat = [
            'id' => 'chat-1',
            'attendance_id' => 501,
            'from' => '5511999990000',
            'status' => 3,
            'attendant_kind' => 'finished',
            'user_attending' => ['id' => 77, 'name' => 'Atendente'],
            'created_at' => '2026-12-07T12:00:00.000Z',
        ];
        $message = fn (int $id, string $time, string $from, array $extra = []): array => [
            'id' => $id,
            'created_at' => "2026-12-07T{$time}:00.000Z",
            'from' => $from,
            'user_id' => $from === 'team' ? 77 : null,
            'internal' => false,
            'message' => 'segredo da conversa',
            ...$extra,
        ];

        Http::fake(fn (Request $request) => str_contains($request->url(), '/messages')
            ? Http::response(['summary_text' => 'segredo', 'data' => [
                $message(8, '13:00', 'bot'),
                $message(7, '12:50', 'team'),
                $message(6, '12:30', 'client'),
                $message(5, '12:20', 'team', ['internal' => true]),
                $message(4, '12:10', 'team'),
                $message(3, '12:08', 'team', ['send_error' => 'falhou']),
                $message(2, '12:01', 'bot'),
                $message(1, '12:00', 'client'),
            ]])
            : Http::response(['data' => [$chat]]));
    }
}

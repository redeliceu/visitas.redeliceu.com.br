<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// D-040: off until SELLFLUX_SYNC_ENABLED is set, after a --dry-run check.
Schedule::command('sellflux:sync-sellers')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->when(fn (): bool => (bool) config('services.sellflux.sync_enabled'));

// D-051: velocidade da primeira resposta. Off until SELLFLUX_TIMES_ENABLED is set.
Schedule::command('sellflux:collect-times')
    ->everyThirtyMinutes()
    ->withoutOverlapping(120)
    ->when(fn (): bool => (bool) config('services.sellflux.times_enabled'));

// D-042: weekdays at 09:00 (Brasília). Off until GOOGLE_SHEETS_IMPORT_ENABLED
// is set, after a --dry-run check.
// Também de 15 em 15 minutos, das 07:00 às 21:00, só nas planilhas que mudaram
// (impressão digital do Drive). A planilha continua mandando (D-054); a rodada
// das 09:00 abaixo segue completa, como rede de segurança.
Schedule::command('planilhas:importar-leads --somente-alteradas')
    ->everyFifteenMinutes()
    ->between('07:00', '21:00')
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping(30)
    ->when(fn (): bool => (bool) config('services.google_sheets.import_enabled'));

Schedule::command('planilhas:importar-leads')
    ->weekdays()
    ->at('09:00')
    ->timezone('America/Sao_Paulo')
    ->withoutOverlapping(120)
    ->when(fn (): bool => (bool) config('services.google_sheets.import_enabled'));

// D-053: matrículas do Sponte. Off until SPONTE_SYNC_ENABLED is set.
Schedule::command('sponte:sincronizar')
    ->hourly()
    ->withoutOverlapping(30)
    ->when(fn (): bool => (bool) config('services.sponte.sync_enabled'));

// D-043: apuração dos desafios entre unidades a cada 15 minutos.
Schedule::command('desafios:apurar')
    ->everyFifteenMinutes()
    ->withoutOverlapping(30);

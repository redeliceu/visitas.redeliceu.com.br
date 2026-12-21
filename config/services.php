<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'lead_api' => [
        'token' => env('LEADS_API_TOKEN'),
    ],

    // Tokens are per project and live encrypted on each unit (unidades.sellflux_token).
    'sellflux' => [
        'base_url' => env('SELLFLUX_BASE_URL', 'https://apis.sellflux.app'),
        'timeout' => (int) env('SELLFLUX_TIMEOUT', 10),
        // The scheduler only runs sellflux:sync-sellers when this is on (D-040).
        'sync_enabled' => (bool) env('SELLFLUX_SYNC_ENABLED', false),
        'sync_limit' => (int) env('SELLFLUX_SYNC_LIMIT', 50),
        // Velocidade da primeira resposta para o painel do gestor (D-051).
        'times_enabled' => (bool) env('SELLFLUX_TIMES_ENABLED', false),
        'times_days' => (int) env('SELLFLUX_TIMES_DAYS', 7),
        'times_limit' => (int) env('SELLFLUX_TIMES_LIMIT', 300),
    ],

    // Matrículas e rematrículas do Sponte, lidas da base de cada unidade (D-053).
    'sponte' => [
        // Liga a sincronização agendada.
        'sync_enabled' => (bool) env('SPONTE_SYNC_ENABLED', false),
        // Faz as telas contarem pelo Sponte; ligar só depois de conferir os totais.
        'contagem_enabled' => (bool) env('SPONTE_CONTAGEM_ENABLED', false),
        'ano_letivo' => (int) env('SPONTE_ANO_LETIVO', 2027),
        'situacoes' => array_map('trim', explode(',', (string) env('SPONTE_SITUACOES', 'Pré Matrícula'))),
        'view' => env('SPONTE_DB_VIEW', 'vw_visitas_matriculas'),
        // D-067: sugestão do contrato na conferência de matrícula. O segredo
        // é o mesmo da view de chaves (database/sql/sponte_view_chaves.sql);
        // vazio desliga a leitura das chaves.
        'chave_segredo' => (string) env('SPONTE_CHAVE_SEGREDO', ''),
        'chaves_view' => env('SPONTE_DB_VIEW_CHAVES', 'vw_visitas_matricula_chaves'),
        // Mostra as sugestões na tela de conferência (sem baixa automática).
        'sugestoes_enabled' => (bool) env('SPONTE_SUGESTOES_ENABLED', false),
    ],

    // Daily import of each school's Google spreadsheet (D-042). The service
    // account JSON stays on the server, outside version control.
    'google_sheets' => [
        'credentials' => env('GOOGLE_SHEETS_CREDENTIALS', storage_path('app/private/google-service-account.json')),
        'timeout' => (int) env('GOOGLE_SHEETS_TIMEOUT', 60),
        // The scheduler only runs planilhas:importar-leads when this is on.
        'import_enabled' => (bool) env('GOOGLE_SHEETS_IMPORT_ENABLED', false),
    ],

];

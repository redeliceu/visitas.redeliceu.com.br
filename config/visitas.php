<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Assumir lead da fila
    |--------------------------------------------------------------------------
    |
    | Desativado em 21/12/2026: por enquanto a atribuição de vendedor vem só
    | da sincronização com a planilha. O código (rota, botões e testes) segue
    | no sistema; para reativar, LEAD_CLAIM_ENABLED=true no .env.
    |
    */

    'lead_claim' => (bool) env('LEAD_CLAIM_ENABLED', false),

];

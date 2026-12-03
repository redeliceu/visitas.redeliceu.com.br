<?php

namespace App\Support\GoogleSheets;

use RuntimeException;

class GoogleCredentialsMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('As credenciais da conta de serviço do Google não estão configuradas no servidor (GOOGLE_SHEETS_CREDENTIALS).');
    }
}

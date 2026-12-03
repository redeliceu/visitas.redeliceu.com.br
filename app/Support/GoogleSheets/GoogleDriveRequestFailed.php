<?php

namespace App\Support\GoogleSheets;

use RuntimeException;

/**
 * The message never carries the response body, since it may end up in the
 * logs. $reason is Google's own short error text, kept for the admin screen.
 */
class GoogleDriveRequestFailed extends RuntimeException
{
    public function __construct(
        public readonly ?int $status,
        public readonly ?string $reason = null,
    ) {
        parent::__construct(
            $status === null
                ? 'Google Drive request failed: connection error.'
                : "Google Drive request failed: HTTP {$status}.",
        );
    }

    /**
     * Message for the admin screens.
     */
    public function describe(?string $serviceAccount): string
    {
        $account = $serviceAccount !== null ? " ({$serviceAccount})" : '';

        return match (true) {
            $this->status === null => 'Não foi possível conectar ao Google. Tente novamente em instantes.',
            in_array($this->status, [403, 404], true) => "A conta de serviço{$account} não consegue abrir a planilha. Confira o link e compartilhe a planilha com ela como Leitor.",
            in_array($this->status, [400, 401], true) => 'O Google recusou a credencial da conta de serviço. Confira o arquivo de credenciais no servidor.',
            default => "O Google retornou um erro ao baixar a planilha (HTTP {$this->status}".($this->reason !== null ? ": {$this->reason}" : '').').',
        };
    }
}

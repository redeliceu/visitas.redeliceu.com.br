<?php

namespace App\Support\GoogleSheets;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only access to Google Drive through a service account (D-042). The
 * account only sees files shared with it, and only as a reader: the scope
 * asked for is drive.readonly.
 */
class GoogleDriveClient
{
    public const NATIVE_SHEET = 'application/vnd.google-apps.spreadsheet';

    public const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const XLS = 'application/vnd.ms-excel';

    private const SCOPE = 'https://www.googleapis.com/auth/drive.readonly';

    private const DRIVE_URL = 'https://www.googleapis.com/drive/v3/files/';

    private const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public function __construct(
        private readonly string $clientEmail,
        private readonly string $privateKey,
        private readonly string $tokenUri = self::DEFAULT_TOKEN_URI,
    ) {}

    /**
     * @throws GoogleCredentialsMissing
     */
    public static function fromConfig(): self
    {
        $credentials = self::credentials();

        if ($credentials === null) {
            throw new GoogleCredentialsMissing;
        }

        return new self(
            $credentials['client_email'],
            $credentials['private_key'],
            $credentials['token_uri'] ?? self::DEFAULT_TOKEN_URI,
        );
    }

    /**
     * The service account e-mail is not a secret: it is what the schools
     * share their spreadsheets with, so the admin screen shows it.
     */
    public static function serviceAccountEmail(): ?string
    {
        return self::credentials()['client_email'] ?? null;
    }

    /**
     * Accepts a full Google link or the bare file id.
     */
    public static function fileIdFrom(string $value): ?string
    {
        $value = trim($value);

        if (preg_match('~/(?:spreadsheets/)?d/([A-Za-z0-9_-]{20,})~', $value, $matches)) {
            return $matches[1];
        }

        if (preg_match('~[?&]id=([A-Za-z0-9_-]{20,})~', $value, $matches)) {
            return $matches[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{20,128}$/', $value) ? $value : null;
    }

    /**
     * Impressão digital da planilha (data de modificação, versão e checksum),
     * sem baixar o arquivo: serve para pular a importação quando nada mudou.
     *
     * @throws GoogleDriveRequestFailed
     */
    public function fingerprint(string $fileId): string
    {
        $metadata = $this->send(fn (PendingRequest $request) => $request->get(self::DRIVE_URL.rawurlencode($fileId), [
            'fields' => 'id,modifiedTime,version,md5Checksum',
            'supportsAllDrives' => 'true',
        ]))->json();

        return sha1((string) json_encode([
            $metadata['modifiedTime'] ?? null,
            $metadata['version'] ?? null,
            $metadata['md5Checksum'] ?? null,
        ]));
    }

    /**
     * Saves the spreadsheet as .xlsx at $target and returns the file name.
     * Native Google Sheets are exported; uploaded Excel files are downloaded.
     *
     * @throws GoogleDriveRequestFailed
     */
    public function downloadSpreadsheet(string $fileId, string $target): string
    {
        $metadata = $this->send(fn (PendingRequest $request) => $request->get(self::DRIVE_URL.rawurlencode($fileId), [
            'fields' => 'id,name,mimeType',
            'supportsAllDrives' => 'true',
        ]))->json();

        $mimeType = is_array($metadata) ? ($metadata['mimeType'] ?? null) : null;
        $name = is_array($metadata) && is_string($metadata['name'] ?? null) ? $metadata['name'] : $fileId;

        $url = match ($mimeType) {
            self::NATIVE_SHEET => self::DRIVE_URL.rawurlencode($fileId).'/export?'.http_build_query(['mimeType' => self::XLSX]),
            self::XLSX, self::XLS => self::DRIVE_URL.rawurlencode($fileId).'?'.http_build_query(['alt' => 'media', 'supportsAllDrives' => 'true']),
            default => throw new GoogleDriveRequestFailed(415, 'o arquivo não é uma planilha do Google nem do Excel'),
        };

        $body = $this->send(fn (PendingRequest $request) => $request->get($url))->body();

        if (file_put_contents($target, $body) === false) {
            throw new GoogleDriveRequestFailed(500, 'não foi possível gravar a planilha baixada');
        }

        return $name;
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws GoogleDriveRequestFailed
     */
    private function send(callable $call): Response
    {
        try {
            $response = $call(Http::withToken($this->accessToken())
                ->timeout((int) config('services.google_sheets.timeout', 60))
                ->retry(3, 1000, fn (Throwable $exception): bool => $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && in_array($exception->response->status(), [429, 500, 502, 503, 504], true)), throw: false));
        } catch (ConnectionException) {
            throw new GoogleDriveRequestFailed(null);
        }

        if (! $response->successful()) {
            $reason = $response->json('error.message');

            throw new GoogleDriveRequestFailed(
                $response->status(),
                is_string($reason) ? mb_substr($reason, 0, 200) : null,
            );
        }

        return $response;
    }

    /**
     * OAuth service-account flow: a JWT signed with the account's private
     * key is traded for an access token, cached until shortly before expiry.
     *
     * @throws GoogleDriveRequestFailed
     */
    private function accessToken(): string
    {
        $key = 'google-drive:token:'.sha1($this->clientEmail);
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::asForm()->timeout(20)->post($this->tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $this->signedAssertion(),
            ]);
        } catch (ConnectionException) {
            throw new GoogleDriveRequestFailed(null);
        }

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token)) {
            $reason = $response->json('error_description');

            throw new GoogleDriveRequestFailed(
                $response->successful() ? 401 : $response->status(),
                is_string($reason) ? mb_substr($reason, 0, 200) : null,
            );
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 3600);
        Cache::put($key, $token, max(60, $expiresIn - 300));

        return $token;
    }

    private function signedAssertion(): string
    {
        $now = time();
        $segments = [
            $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            $this->base64Url((string) json_encode([
                'iss' => $this->clientEmail,
                'scope' => self::SCOPE,
                'aud' => $this->tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        $signature = '';
        $key = openssl_pkey_get_private($this->privateKey);

        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GoogleDriveRequestFailed(401, 'a chave privada da conta de serviço é inválida');
        }

        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @return array{client_email: string, private_key: string, token_uri?: string}|null
     */
    private static function credentials(): ?array
    {
        $path = config('services.google_sheets.credentials');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (
            ! is_array($data)
            || ! is_string($data['client_email'] ?? null)
            || ! is_string($data['private_key'] ?? null)
        ) {
            return null;
        }

        $credentials = [
            'client_email' => $data['client_email'],
            'private_key' => $data['private_key'],
        ];

        if (is_string($data['token_uri'] ?? null)) {
            $credentials['token_uri'] = $data['token_uri'];
        }

        return $credentials;
    }
}

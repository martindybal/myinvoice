<?php

declare(strict_types=1);

namespace MyInvoice\Service\Backup;

use GuzzleHttp\ClientInterface;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Auth\SecretEncryption;
use RuntimeException;

/** Veřejný klient Entra. Interaktivní souhlas jen v CLI, cron obnovuje přístup bez obsluhy. */
final class OneDriveSession
{
    private const AUTH = 'https://login.microsoftonline.com/common/oauth2/v2.0/';
    private const SCOPE = 'offline_access https://graph.microsoft.com/Files.ReadWrite.AppFolder';
    private readonly string $clientId;
    private readonly string $dir;
    private readonly SecretEncryption $crypto;

    public function __construct(Config $config, private readonly ClientInterface $http)
    {
        $this->clientId = trim((string) $config->get('cron.backup.onedrive_client_id', ''));
        $this->dir = ($config->dataDir() ?? RuntimePaths::base()) . '/private/onedrive';
        $this->crypto = new SecretEncryption($config);
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $this->clientId)
            || $this->crypto->validateKey() !== null) {
            throw new RuntimeException('Invalid OneDrive configuration');
        }
    }

    /** @param callable(string,string):void $showCode */
    public function connect(callable $showCode): void
    {
        $start = $this->request('devicecode', ['scope' => self::SCOPE]);
        if (empty($start['device_code']) || empty($start['verification_uri']) || empty($start['user_code'])) {
            throw new RuntimeException('Device authorization unavailable');
        }
        $deadline = time() + min(1800, (int) ($start['expires_in'] ?? 900));
        $interval = max(5, (int) ($start['interval'] ?? 5));
        $showCode($start['verification_uri'], $start['user_code']);
        while (time() + $interval < $deadline) {
            sleep($interval);
            $result = $this->request('token', [
                'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
                'device_code' => $start['device_code'],
            ]);
            if (($result['error'] ?? '') === 'authorization_pending') {
                continue;
            }
            if (($result['error'] ?? '') === 'slow_down') {
                $interval += 5;
                continue;
            }
            if (empty($result['refresh_token']) || empty($result['access_token'])) {
                throw new RuntimeException('Device authorization failed');
            }
            $this->locked(function () use ($result): void {
                $this->save($result['refresh_token']);
            });
            return;
        }
        throw new RuntimeException('Device authorization expired');
    }

    public function token(): string
    {
        return $this->locked(function (): string {
            $stored = @file_get_contents($this->dir . '/session.enc');
            if (!$stored || !$this->crypto->isEncrypted($stored)) {
                throw new RuntimeException('OneDrive is not connected');
            }
            $session = json_decode($this->crypto->decrypt($stored), true, flags: JSON_THROW_ON_ERROR);
            if (($session['client'] ?? '') !== $this->clientId || empty($session['refresh'])) {
                throw new RuntimeException('OneDrive client has changed');
            }
            $result = $this->request('token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => $session['refresh'],
                'scope' => self::SCOPE,
            ]);
            if (empty($result['access_token'])) {
                throw new RuntimeException('OneDrive reauthorization required');
            }
            if (!empty($result['refresh_token'])) {
                $this->save($result['refresh_token']);
            }
            return $result['access_token'];
        });
    }

    public function disconnect(): void
    {
        $this->locked(function (): void {
            $path = $this->dir . '/session.enc';
            if (is_file($path) && !@unlink($path)) {
                throw new RuntimeException('Cannot remove local authorization');
            }
        });
    }

    private function request(string $operation, array $params): array
    {
        $response = $this->http->request('POST', self::AUTH . $operation, [
            'allow_redirects' => false, 'http_errors' => false, 'timeout' => 30,
            'form_params' => ['client_id' => $this->clientId] + $params,
        ]);
        if (!in_array($response->getStatusCode(), [200, 400], true)) {
            throw new RuntimeException('Identity service unavailable');
        }
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function locked(callable $action): mixed
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Cannot create private directory');
        }
        $handle = @fopen($this->dir . '/session.lock', 'c');
        if (!$handle) {
            throw new RuntimeException('Cannot open session lock');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Cannot lock session');
            }
            return $action();
        } finally {
            fclose($handle);
        }
    }

    private function save(#[\SensitiveParameter] string $refresh): void
    {
        $payload = $this->crypto->encrypt(json_encode(
            ['client' => $this->clientId, 'refresh' => $refresh], JSON_THROW_ON_ERROR
        ));
        $path = $this->dir . '/session.enc';
        $tmp = $path . '.' . bin2hex(random_bytes(8));
        try {
            if (@file_put_contents($tmp, $payload, LOCK_EX) !== strlen($payload)
                || !@chmod($tmp, 0600) || !@rename($tmp, $path)) {
                throw new RuntimeException('Cannot persist OneDrive authorization');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}

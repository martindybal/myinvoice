<?php

declare(strict_types=1);

namespace MyInvoice\Service\Backup;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Cron\BackupEncryption;
use MyInvoice\Service\Cron\CronRun;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Přenáší pouze dokončené šifrované ZIPy do složky aplikace na OneDrivu. */
final class OneDriveBackup
{
    private const DRIVE = 'https://graph.microsoft.com/v1.0/me/drive';
    private const CHUNK = 16 * 320 * 1024;

    public function __construct(private readonly ClientInterface $http) {}

    /** @param array<string,mixed> $report */
    public static function finish(Config $config, CronRun $run, array $report, string $file, string $kind): int
    {
        if ((string) $config->get('cron.backup.onedrive_client_id', '') !== '') {
            try {
                (new self(new Client()))->upload($config, $file, $kind);
                $report['onedrive'] = 'ok';
            } catch (Throwable) {
                // Guzzle výjimky mohou obsahovat dočasnou upload URL nebo část HTTP odpovědi.
                $message = 'Místní ZIP vznikl, záloha na OneDrive selhala. Zkontrolujte heslo, propojení a volné místo.';
                $report['onedrive'] = 'error';
                $run->finish('error', $report, $message, 1);
                fwrite(STDERR, $message . "\n");
                return 1;
            }
        }
        $run->finish('ok', $report);
        return 0;
    }

    public function upload(Config $config, string $path, string $kind): void
    {
        if (!in_array($kind, ['db', 'pdf', 'documents'], true)
            || trim(BackupEncryption::passwordFromConfig($config)) === '') {
            throw new RuntimeException('An encrypted backup is required');
        }
        $zip = new ZipArchive();
        if (is_link($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot open backup');
        }
        try {
            if ($zip->numFiles < 1) {
                throw new RuntimeException('Empty backup');
            }
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                if (($zip->statIndex($i)['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    throw new RuntimeException('Unencrypted entry');
                }
            }
        } finally {
            $zip->close();
        }

        $stream = @fopen($path, 'rb');
        if (!$stream) {
            throw new RuntimeException('Archive unavailable');
        }
        try {
            $size = fstat($stream)['size'];
            $token = (new OneDriveSession($config, $this->http))->token();
            $auth = ['Authorization' => 'Bearer ' . $token];
            $folder = $this->graph('GET', '/special/approot', ['headers' => $auth]);
            if (empty($folder['id'])) {
                throw new RuntimeException('No app folder');
            }
            $name = $kind . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
            $session = $this->graph('POST', '/items/' . rawurlencode($folder['id']) . ':/' . $name . ':/createUploadSession', [
                'headers' => $auth,
                'json' => ['item' => ['@microsoft.graph.conflictBehavior' => 'fail', 'name' => $name]],
            ]);
            $this->send($session['uploadUrl'] ?? '', $stream, $size);
        } finally {
            fclose($stream);
        }
    }

    private function graph(string $method, string $path, array $options): array
    {
        $response = $this->http->request($method, self::DRIVE . $path, $options + [
            'allow_redirects' => false, 'http_errors' => false, 'timeout' => 60,
        ]);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Microsoft Graph unavailable');
        }
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param resource $stream */
    private function send(#[\SensitiveParameter] string $url, $stream, int $size): void
    {
        $uri = parse_url($url);
        if (($uri['scheme'] ?? '') !== 'https' || isset($uri['user']) || isset($uri['pass'])
            || ($uri['port'] ?? 443) !== 443
            || !preg_match('/\.(?:1drv\.com|onedrive\.com|sharepoint\.com|storage\.live\.com)$/iD', $uri['host'] ?? '')) {
            throw new RuntimeException('Unexpected OneDrive upload URL');
        }
        // Upload session má vlastní autorizaci. Bearer patří výhradně na graph.microsoft.com.
        for ($offset = 0; $offset < $size; $offset += $length) {
            $length = min(self::CHUNK, $size - $offset);
            $bytes = stream_get_contents($stream, $length);
            if ($bytes === false || strlen($bytes) !== $length) {
                throw new RuntimeException('Incomplete read');
            }
            $next = $offset + $length;
            $result = $this->http->request('PUT', $url, [
                'allow_redirects' => false, 'http_errors' => false, 'timeout' => 180,
                'headers' => [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Range' => sprintf('bytes %d-%d/%d', $offset, $next - 1, $size),
                ],
                'body' => $bytes,
            ]);
            if (!in_array($result->getStatusCode(), [200, 201, 202], true)) {
                throw new RuntimeException('Upload rejected');
            }
            $body = json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if ($next === $size) {
                if (!in_array($result->getStatusCode(), [200, 201], true)
                    || empty($body['id']) || ($body['size'] ?? null) !== $size) {
                    throw new RuntimeException('OneDrive did not confirm the entire backup');
                }
            } elseif ($result->getStatusCode() !== 202
                || !str_starts_with($body['nextExpectedRanges'][0] ?? '', $next . '-')) {
                throw new RuntimeException('OneDrive did not acknowledge the chunk');
            }
        }
    }
}

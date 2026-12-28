<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\Backup;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\Backup\OneDriveBackup;
use MyInvoice\Service\Backup\OneDriveSession;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

final class OneDriveBackupTest extends TestCase
{
    private string $dir;
    private Config $config;
    private array $history = [];
    private MockHandler $mock;
    private Client $client;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/myinvoice-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/private/onedrive', 0700, true);
        $this->config = new Config([
            'app' => ['secret_encryption_key' => base64_encode(random_bytes(32))],
            'cron' => ['backup' => [
                'onedrive_client_id' => '00000000-0000-0000-0000-000000000001',
                'password' => bin2hex(random_bytes(24)),
            ]],
        ], $this->dir);
        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->client = new Client(['handler' => $stack]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/private/onedrive/*') as $path) {
            unlink($path);
        }
        @unlink($this->dir . '/test.zip');
        rmdir($this->dir . '/private/onedrive');
        rmdir($this->dir . '/private');
        rmdir($this->dir);
    }

    private function archive(bool $encrypted = true, int $bytes = 100): string
    {
        $file = $this->dir . '/test.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($file, ZipArchive::CREATE));
        $zip->addFromString('sample.txt', random_bytes($bytes));
        $zip->setCompressionName('sample.txt', ZipArchive::CM_STORE);
        if ($encrypted) {
            $zip->setEncryptionName('sample.txt', ZipArchive::EM_AES_256, $this->config->get('cron.backup.password'));
        }
        self::assertTrue($zip->close());
        return $file;
    }

    private function authorize(string $url = 'https://test.up.1drv.com/upload'): void
    {
        $crypto = new SecretEncryption($this->config);
        file_put_contents($this->dir . '/private/onedrive/session.enc', $crypto->encrypt(json_encode([
            'refresh' => 'previous', 'client' => $this->config->get('cron.backup.onedrive_client_id'),
        ])));
        $this->mock->append(
            new Response(200, [], '{"access_token":"synthetic","refresh_token":"rotated"}'),
            new Response(200, [], '{"id":"app-root"}'),
            new Response(200, [], json_encode(['uploadUrl' => $url])),
        );
    }

    public function testUploadUsesOnlyAppFolderAndRotatesEncryptedSession(): void
    {
        $this->authorize();
        $file = $this->archive(true, 5242880);
        $this->mock->append(
            new Response(202, [], '{"nextExpectedRanges":["5242880-"]}'),
            new Response(201, [], json_encode(['id' => 'test', 'size' => filesize($file)])),
        );
        (new OneDriveBackup($this->client))->upload($this->config, $file, 'db');
        self::assertCount(5, $this->history);
        $requests = array_column($this->history, 'request');
        self::assertStringContainsString('Files.ReadWrite.AppFolder', (string) $requests[0]->getBody());
        self::assertSame('/v1.0/me/drive/special/approot', $requests[1]->getUri()->getPath());
        self::assertStringContainsString('/items/app-root:/db-', $requests[2]->getUri()->getPath());
        self::assertSame('Bearer synthetic', $requests[2]->getHeaderLine('Authorization'));
        foreach ([$requests[3], $requests[4]] as $part) {
            self::assertSame('PUT', $part->getMethod());
            self::assertFalse($part->hasHeader('Authorization'));
        }
        self::assertSame('bytes 0-5242879/' . filesize($file), $requests[3]->getHeaderLine('Content-Range'));
        self::assertSame(file_get_contents($file), (string) $requests[3]->getBody() . (string) $requests[4]->getBody());
        $path = $this->dir . '/private/onedrive/session.enc';
        $saved = file_get_contents($path);
        self::assertStringNotContainsString('rotated', $saved);
        self::assertSame('rotated', json_decode((new SecretEncryption($this->config))->decrypt($saved), true)['refresh']);
        (new OneDriveSession($this->config, $this->client))->disconnect();
        self::assertFileDoesNotExist($path);
    }

    public function testRejectsUnencryptedArchiveBeforeNetwork(): void
    {
        $this->authorize();
        try {
            (new OneDriveBackup($this->client))->upload($this->config, $this->archive(false), 'pdf');
            self::fail('Plaintext was accepted');
        } catch (RuntimeException) {
            self::assertSame([], $this->history);
        }
    }

    public function testDeviceAuthorizationSavesOnlyEncryptedRefreshToken(): void
    {
        $this->mock->append(
            new Response(200, [], json_encode([
                'device_code' => 'example', 'user_code' => 'TEST', 'expires_in' => 60,
                'verification_uri' => 'https://example.invalid/',
            ])),
            new Response(200, [], '{"access_token":"synthetic","refresh_token":"authorized"}'),
        );
        (new OneDriveSession($this->config, $this->client))->connect(
            static function (string $url, string $code): void {
                self::assertSame('https://example.invalid/', $url);
                self::assertSame('TEST', $code);
            }
        );
        self::assertSame('/common/oauth2/v2.0/devicecode', $this->history[0]['request']->getUri()->getPath());
        $saved = file_get_contents($this->dir . '/private/onedrive/session.enc');
        $crypto = new SecretEncryption($this->config);
        self::assertTrue($crypto->isEncrypted($saved));
        $data = json_decode($crypto->decrypt($saved), true);
        self::assertSame(['client' => $this->config->get('cron.backup.onedrive_client_id'), 'refresh' => 'authorized'], $data);
    }

    public function testRevokedAuthorizationStopsBeforeUploading(): void
    {
        $this->authorize();
        $this->mock->reset();
        $this->mock->append(new Response(400, [], '{"error":"invalid_grant"}'));
        try {
            (new OneDriveBackup($this->client))->upload($this->config, $this->archive(), 'db');
            self::fail('Revoked authorization was accepted');
        } catch (RuntimeException) {
            self::assertCount(1, $this->history);
        }
    }

    public function testUploadRequiresSizeConfirmationAndPreservesLocalFile(): void
    {
        $this->authorize();
        $this->mock->append(new Response(201, [], '{"id":"test","size":1}'));
        $file = $this->archive();
        try {
            (new OneDriveBackup($this->client))->upload($this->config, $file, 'documents');
            self::fail('Size mismatch was accepted');
        } catch (RuntimeException) {
            self::assertCount(4, $this->history);
            self::assertFileExists($file);
        }
    }

    public function testRedirectIsNotFollowed(): void
    {
        $this->authorize();
        $this->mock->append(new Response(307, ['Location' => 'https://example.invalid/']));
        $this->expectException(RuntimeException::class);
        (new OneDriveBackup($this->client))->upload($this->config, $this->archive(), 'db');
    }

    public function testRejectsUnknownUploadHost(): void
    {
        $this->authorize('https://example.invalid/upload');
        $this->expectException(RuntimeException::class);
        (new OneDriveBackup($this->client))->upload($this->config, $this->archive(), 'db');
    }
}

<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Backup\OneDriveSession;
use MyInvoice\Service\Cron\BackupEncryption;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../vendor/autoload.php';

$command = $argv[1] ?? '';
if (!in_array($command, ['connect', 'disconnect'], true)) {
    fwrite(STDERR, "php api/bin/onedrive.php connect|disconnect\n");
    exit(2);
}
try {
    $config = Config::load(dirname(__DIR__, 2));
    $session = new OneDriveSession($config, new Client());
    if ($command === 'disconnect') {
        $session->disconnect();
        echo "Místní propojení odstraněno. Odeberte také souhlas v účtu Microsoft.\n";
        exit(0);
    }
    if (!stream_isatty(STDOUT)) {
        throw new RuntimeException('Interactive console required');
    }
    if (trim(BackupEncryption::passwordFromConfig($config)) === '') {
        fwrite(STDERR, "Nejdřív nastavte heslo k ZIP zálohám.\n");
        exit(1);
    }
    $session->connect(static function (string $url, string $code): void {
        echo "V prohlížeči otevřete $url a zadejte jednorázový kód $code.\n";
    });
    echo "Souhlas uložen. Spusťte cron-backup.php a ověřte soubor v OneDrivu.\n";
} catch (Throwable) {
    // Výjimka HTTP může obsahovat autorizační data.
    fwrite(STDERR, "Propojení selhalo. Zkontrolujte interaktivní terminál, ID aplikace, šifrovací klíč, oprávnění a zápis do private/.\n");
    exit(1);
}

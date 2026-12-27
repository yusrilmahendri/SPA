<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function failGateway(string $message): never
{
    fwrite(STDERR, "[gateway] $message\n");
    exit(1);
}

$url = rtrim((string) config('sapa.gateway_url'), '/');
$token = (string) config('sapa.gateway_token');
if (! preg_match('~^http://127\.0\.0\.1:([1-9]\d{0,4})$~D', $url, $matches) || (int) $matches[1] > 65535) {
    failGateway('WHATSAPP_GATEWAY_URL harus http://127.0.0.1:PORT (1–65535).');
}
if (strlen(trim($token)) < 32) {
    failGateway('WHATSAPP_GATEWAY_TOKEN Laravel minimal 32 karakter.');
}

if (($argv[1] ?? '') === 'check') {
    // Read the effective environment exactly as npm start does, without printing the secret.
    $dir = __DIR__.'/../services/whatsapp-gateway';
    $probe = new Process(['node', '--env-file-if-exists=.env', '-e', <<<'JS'
        const { PORT = "3001", WHATSAPP_GATEWAY_TOKEN = "" } = process.env;
        console.log(JSON.stringify({
            node: parseInt(process.versions.node),
            port: PORT,
            digest: require("node:crypto").createHash("sha256").update(WHATSAPP_GATEWAY_TOKEN).digest("hex")
        }));
        JS], $dir);
    if ($probe->run() !== 0 || ($env = json_decode($probe->getOutput(), true))['node'] < 24) {
        failGateway('Periksa Node.js >= 24 dan file .env gateway.');
    }
    if ($matches[1] !== $env['port']) {
        failGateway('PORT gateway harus sama dengan port WHATSAPP_GATEWAY_URL. Periksa juga cache konfigurasi Laravel.');
    }
    if (! hash_equals(hash('sha256', $token), $env['digest'])) {
        failGateway('WHATSAPP_GATEWAY_TOKEN Laravel dan gateway berbeda. Periksa kedua .env dan cache konfigurasi Laravel.');
    }
    if (! is_file($dir.'/node_modules/typescript/bin/tsc') || ! is_file($dir.'/node_modules/puppeteer/package.json')) {
        failGateway('Dependensi gateway belum lengkap. Jalankan npm --prefix services/whatsapp-gateway ci.');
    }
    $socket = @stream_socket_client('tcp://127.0.0.1:'.$matches[1], $errno, $error, 1);
    if ($socket) {
        fclose($socket);
        failGateway("Port $matches[1] sudah digunakan. Periksa gateway aktif sebelum menjalankan composer run dev lagi.");
    }
    exit(0);
}

$deadline = microtime(true) + 30;
do {
    try {
        $response = Http::withoutRedirecting()->timeout(2)->get($url.'/health');
        if ($response->ok() && $response->json('ok') === true) {
            echo "[gateway] $url/health OK\n";
            exit(0);
        }
        $reason = 'HTTP '.$response->status();
    } catch (ConnectionException) {
        $reason = 'koneksi gagal';
    }
    usleep(300000);
} while (microtime(true) < $deadline);
failGateway("$url/health belum siap setelah 30 detik ($reason).");

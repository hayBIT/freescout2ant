<?php

/**
 * Eigener Prozess für TokenServiceTest::testConcurrentProcessesRefreshOnlyOnce().
 * Argumente: Storage-Verzeichnis, APP_KEY (base64), Protokolldatei der Refreshs.
 */

require __DIR__ . '/../bootstrap.php';

use AmeiseTests\Support\TestApplication;
use AmeiseTests\Support\TestEnvironment;
use GuzzleHttp\Response;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;

[, $storage, $key, $log] = $argv;

TestEnvironment::$storage = $storage;
TestEnvironment::$config = ['ameisemodule.ameise_log_status' => false];
TestEnvironment::$app = new TestApplication();
TestEnvironment::$app->instance('encrypter', new Encrypter(base64_decode($key), 'AES-256-CBC'));
Facade::setFacadeApplication(TestEnvironment::$app);

// Langsamer Auth-Server, damit sich die Prozesse sicher überschneiden.
\GuzzleHttp\Client::$responses = [
    '/oauth2/token' => function () use ($log) {
        file_put_contents($log, "refresh\n", FILE_APPEND | LOCK_EX);
        usleep(500000);

        return new Response(200, ['access_token' => 'token-' . getmypid(), 'refresh_token' => 'rt-2', 'expires_in' => 3600]);
    },
    '/userinfo' => new Response(200, ['sub' => 'MA1']),
];

echo (new \Modules\AmeiseModule\Services\TokenService('', 7))->getAccessToken();

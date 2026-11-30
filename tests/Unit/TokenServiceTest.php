<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Response;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Facade;
use Modules\AmeiseModule\Services\TokenService;

class TokenServiceTest extends TestCase
{
    private function writeLegacyFile(array $tokens): void
    {
        file_put_contents(TokenService::tokenPath(7), json_encode($tokens));
    }

    private function fakeAuthServer(): void
    {
        Client::$responses = [
            '/oauth2/token' => new Response(200, ['access_token' => 'new-token', 'refresh_token' => 'rt-2', 'expires_in' => 3600]),
            '/userinfo' => new Response(200, ['sub' => 'MA1']),
        ];
    }

    private function refreshCalls(): int
    {
        return count(array_filter(Client::$calls, function ($call) {
            return strpos($call['url'], '/oauth2/token') !== false;
        }));
    }

    public function testReadsLegacyPlaintextAndEncryptsOnRefresh(): void
    {
        $this->writeLegacyFile(['access_token' => 'old', 'refresh_token' => 'rt-1', 'expires_in' => '2000-01-01 00:00:00', 'ma' => 'MA1']);
        $this->assertSame('old', TokenService::readTokenFile(TokenService::tokenPath(7))->access_token);
        $this->fakeAuthServer();

        $this->assertSame('new-token', (new TokenService('', 7))->getAccessToken());

        $raw = file_get_contents(TokenService::tokenPath(7));
        $this->assertStringNotContainsString('rt-2', $raw);
        $this->assertStringNotContainsString('new-token', $raw);
        $this->assertSame('rt-1', Client::$calls[0]['options']['form_params']['refresh_token']);
        $this->assertSame('rt-2', TokenService::readTokenFile(TokenService::tokenPath(7), true)['refresh_token']);
        $this->assertSame([], glob(TokenService::tokenPath(7) . '.*.tmp'), 'keine temporären Dateien übrig');
    }

    public function testValidTokenIsUsedWithoutRefresh(): void
    {
        $this->writeLegacyFile(['access_token' => 'valid', 'refresh_token' => 'rt-1', 'expires_in' => date('Y-m-d H:i:s', time() + 3600), 'ma' => 'MA1']);

        $this->assertSame('valid', (new TokenService('', 7))->getAccessToken());
        $this->assertSame(0, $this->refreshCalls());
    }

    public function testFileFromOtherAppKeyIsTreatedAsInvalid(): void
    {
        $this->writeLegacyFile(['access_token' => 'old', 'refresh_token' => 'rt-1', 'expires_in' => '2000-01-01 00:00:00', 'ma' => 'MA1']);
        $this->fakeAuthServer();
        (new TokenService('', 7))->getAccessToken();

        \app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        Facade::clearResolvedInstances();

        $this->assertNull(TokenService::readTokenFile(TokenService::tokenPath(7)));
    }

    public function testIsConnected(): void
    {
        $this->writeLegacyFile(['access_token' => 'x']);

        $this->assertTrue(TokenService::isConnected(7));
        $this->assertFalse(TokenService::isConnected(8));
        $this->assertFalse(TokenService::isConnected(''));
        $this->assertFalse(TokenService::isConnected(null));
    }

    public function testAuthUrlCarriesRandomStateOutsideOfSession(): void
    {
        $service = new TokenService('', 7);
        preg_match('/[?&]state=([^&]*)/', $service->getAuthUrl(), $first);
        preg_match('/[?&]state=([^&]*)/', $service->getAuthUrl(), $second);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first[1]);
        $this->assertNotSame($first[1], $second[1]);
    }

    /**
     * Mehrere Prozesse mit abgelaufenem Token dürfen nur einmal refreshen —
     * sonst verbraucht der erste das Refresh-Token und der zweite trennt den
     * Benutzer (invalid_grant).
     */
    public function testConcurrentProcessesRefreshOnlyOnce(): void
    {
        $this->writeLegacyFile(['access_token' => 'old', 'refresh_token' => 'rt-1', 'expires_in' => '2000-01-01 00:00:00', 'ma' => 'MA1']);
        $key = base64_encode(random_bytes(32));
        $log = \storage_path('refresh-calls.log');

        $processes = [];
        for ($i = 0; $i < 3; $i++) {
            $processes[] = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/refresh_worker.php', \storage_path(), $key, $log],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i]
            );
        }
        $tokens = [];
        foreach ($processes as $i => $process) {
            $tokens[] = trim(stream_get_contents($pipes[$i][1]));
            $errors = stream_get_contents($pipes[$i][2]);
            proc_close($process);
            $this->assertSame('', $errors);
        }

        $this->assertCount(1, file($log), 'genau ein Refresh');
        $this->assertCount(1, array_unique($tokens), 'alle Prozesse erhalten dasselbe Token');
    }
}

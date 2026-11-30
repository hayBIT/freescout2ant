<?php

namespace Modules\AmeiseModule\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Crypt;
use GuzzleHttp\Exception\ClientException as Exception;

class TokenService
{
    private const TOKEN_EXPIRY_SAFETY_BUFFER = 120;

    /**
     * Obergrenze für Anfragen an den Auth-Server. Ein Refresh läuft unter einer
     * Sperre; ohne Timeout könnte ein hängender Aufruf alle anderen Prozesse
     * desselben Benutzers blockieren.
     */
    private const AUTH_REQUEST_TIMEOUT = 20;

    /**
     * Session-Schlüssel des OAuth-`state`. Er bindet den Rücksprung an die
     * Session, die die Anmeldung gestartet hat (Schutz vor Login-CSRF).
     */
    public const STATE_SESSION_KEY = 'ameise_oauth_state';

    private $fileName = '_ant.txt';
    private $access_token;
    private $refresh_token;
    private $clientId;
    private $clientSecret;
    private $scope;
    private $code;
    private $redirectUrl;
    private $ameiseLogStatus;
    private $file;
    private $url;
    public $ma;

    public function __construct($code = '', $userId = '')
    {
        $this->url = (config('ameisemodule.ameise_mode') == 'test' ? 'https://auth.inte.dionera.dev' : 'https://auth.dionera.com');
        $this->file = 'user_' . $userId . $this->fileName;
        $this->redirectUrl = config('ameisemodule.ameise_redirect_uri');
        $this->clientId = config('ameisemodule.ameise_client_id');
        $this->clientSecret = config('ameisemodule.ameise_client_secret');
        $this->scope = config('ameisemodule.ameise_scope');
        $this->code = $code;
        $this->ameiseLogStatus = config('ameisemodule.ameise_log_status');
    }

    public function getAuthUrl()
    {
        return $this->url . '/oauth2/auth?response_type=code&client_id=' . $this->clientId . '&redirect_uri=' . $this->redirectUrl . '&scope=' . $this->scope . '&state=' . $this->oauthState();
    }

    /**
     * Zufälliger `state` je Session. Er bleibt bis zum nächsten Rücksprung
     * gleich, damit mehrere offene Tabs dieselbe gültige Anmelde-URL zeigen;
     * der Rücksprung verbraucht ihn (siehe AmeiseModuleController::auth()).
     *
     * Ohne Session (Cron, Queue) wird die URL nie im Browser aufgerufen; dort
     * genügt ein Wegwerfwert, den der Rücksprung ohnehin ablehnt.
     */
    private function oauthState(): string
    {
        $request = app()->runningInConsole() ? null : request();
        if (!$request || !$request->hasSession()) {
            return bin2hex(random_bytes(16));
        }

        $session = $request->session();
        $state = $session->get(self::STATE_SESSION_KEY);
        if (!is_string($state) || strlen($state) < 32) {
            $state = bin2hex(random_bytes(16));
            $session->put(self::STATE_SESSION_KEY, $state);
        }

        return $state;
    }

    public function getAccessToken()
    {
        try {
            if (!file_exists(storage_path($this->file))) {
                $this->ameiseLogStatus && \Helper::log('token_end_point', 'Token file does not exist. Creating a new file.');
                $result = $this->createTokenFile();
                if(isset($result)){
                    return $result;
                }
            }
            $tokens = $this->readTokens();
            if (!$tokens || empty($tokens->access_token) || empty($tokens->expires_in)) {
                $this->ameiseLogStatus && \Helper::log('token_end_point', 'Token file is invalid or incomplete. Requesting a new token file.');
                $result = $this->createTokenFile();
                if (isset($result)) {
                    return $result;
                }
                $tokens = $this->readTokens();
            }
            $this->access_token = $tokens->access_token;
            if (!empty($tokens->ma)) {
                $this->ma = $tokens->ma;
            } else {
                $this->ameiseLogStatus && \Helper::log('user_info', 'User info missing. Calling userInfo to retrieve it.');
                $this->userInfo();
            }
            if ($this->dateTimePassed($tokens->expires_in, self::TOKEN_EXPIRY_SAFETY_BUFFER)) {
                $this->ameiseLogStatus && \Helper::log('token_end_point', 'Access token is expired or about to expire. Refreshing token.');
                $result = $this->refreshWithLock();
                if (isset($result)) {
                    return $result;
                }
                $tokens = $this->readTokens();
                $this->access_token = $tokens->access_token ?? '';
            }
            $this->ameiseLogStatus && \Helper::log(
                'token_end_point',
                'Access token retrieved successfully. Fingerprint: ' . $this->tokenFingerprint($this->access_token)
            );
            return $this->access_token;
        } catch (\Exception $e) {
            $this->ameiseLogStatus && \Helper::logException($e, 'token_end_point');
        }
    }

    /**
     * Erneuert das Token unter einer Sperre je Benutzer.
     *
     * Oberfläche, Cron-Jobs und Queue-Worker greifen gleichzeitig auf dieselbe
     * Token-Datei zu. Ohne Sperre refreshen zwei Prozesse mit demselben
     * Refresh-Token; rotiert der Auth-Server die Refresh-Tokens, erhält der
     * zweite `invalid_grant` — und der Benutzer würde getrennt. Deshalb liest
     * der Prozess, der die Sperre bekommt, die Datei erneut: Hat ein anderer
     * Prozess inzwischen erneuert, wird dessen Token übernommen.
     */
    private function refreshWithLock()
    {
        $lock = @fopen(storage_path($this->file . '.lock'), 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }

        try {
            $tokens = $this->readTokens();
            if ($tokens && !empty($tokens->access_token) && !empty($tokens->expires_in)
                && !$this->dateTimePassed($tokens->expires_in, self::TOKEN_EXPIRY_SAFETY_BUFFER)
            ) {
                $this->ameiseLogStatus && \Helper::log('token_end_point', 'Token was refreshed by another process meanwhile.');
                $this->access_token = $tokens->access_token;

                return null;
            }

            $this->refresh_token = $tokens->refresh_token ?? '';

            return $this->createTokenFile();
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    private function readTokens()
    {
        return self::readTokenFile(storage_path($this->file));
    }

    /**
     * Pfad der Token-Datei eines Benutzers. Ihr Vorhandensein bedeutet
     * „mit der Ameise verbunden“.
     */
    public static function tokenPath($userId): string
    {
        return storage_path('user_' . $userId . '_ant.txt');
    }

    public static function isConnected($userId): bool
    {
        return !empty($userId) && file_exists(self::tokenPath($userId));
    }

    /**
     * Liest eine Token-Datei. Seit dieser Fassung ist sie mit dem APP_KEY
     * verschlüsselt; ältere Dateien liegen als JSON im Klartext vor und
     * werden weiter gelesen — beim nächsten Schreiben (Refresh) werden sie
     * verschlüsselt. Lässt sich eine Datei nicht entschlüsseln (APP_KEY
     * geändert), gilt sie als ungültig und der Benutzer verbindet sich neu.
     *
     * @return object|array|null
     */
    public static function readTokenFile(string $path, bool $assoc = false)
    {
        if (!file_exists($path)) {
            return null;
        }

        $raw = trim((string) @file_get_contents($path));
        if ($raw === '') {
            return null;
        }

        if ($raw[0] !== '{') {
            try {
                $raw = Crypt::decryptString($raw);
            } catch (\Exception $e) {
                return null;
            }
        }

        $decoded = json_decode($raw, $assoc);

        return ($assoc ? is_array($decoded) : is_object($decoded)) ? $decoded : null;
    }

    /**
     * Schreibt die Token-Datei atomar: erst in eine temporäre Datei, dann per
     * rename() an ihren Platz. Ein gleichzeitig lesender Prozess sieht so nie
     * eine halb geschriebene oder leere Datei, die er für ungültig hielte.
     */
    private function writeTokens($data): bool
    {
        $path = storage_path($this->file);
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        // Zugangsdaten nicht im Klartext auf der Platte ablegen.
        if (file_put_contents($tmp, Crypt::encryptString(json_encode($data))) === false) {
            @unlink($tmp);

            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    public function disconnectAmeise()
    {
        $filePath = storage_path($this->file);
        if (file_exists($filePath)) {
            unlink($filePath);
            return true;
        }
        return false;
    }

    private function dateTimePassed(string $dt_to_check, int $bufferSeconds = 0): bool
    {
        $dt1 = strtotime(date('Y-m-d H:i:s', strtotime($dt_to_check))) - $bufferSeconds;
        $dt2 = strtotime(date('Y-m-d H:i:s'));
        return $dt1 < $dt2;
    }

    public function createTokenFile()
    {
        $filePath = storage_path($this->file);
        try {
            $headers = [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
            ];
            $client = new Client();
            if (empty($this->code) && empty($this->refresh_token)) {
                return json_encode(['error' => 'redirect', 'url' => $this->getAuthUrl()]);
            }
            $requestData = [
                'grant_type' => 'authorization_code',
                'redirect_uri' => $this->redirectUrl,
                'scope' => $this->scope,
                'code' => $this->code
            ];
            if (!empty($this->refresh_token)) {
                $requestData = [
                    'grant_type' => 'refresh_token',
                    'redirect_uri' => $this->redirectUrl,
                    'scope' => $this->scope,
                    'refresh_token' => $this->refresh_token
                ];
            }
            $this->ameiseLogStatus && \Helper::log('token_generate', 'Sending a token request to ' . $this->url . '/oauth2/token');
            $response = $client->post($this->url . '/oauth2/token', [
                'timeout' => self::AUTH_REQUEST_TIMEOUT,
                'headers' => $headers,
                'form_params' => $requestData,
            ]);
            $this->ameiseLogStatus && \Helper::log('token_generate', 'Token request sent with status code: ' . $response->getStatusCode());
            if ($response->getStatusCode() === 200) {
                $responseData = json_decode($response->getBody(), true);
                if (isset($responseData['expires_in'])) {
                    $responseData['expires_in'] = date('Y-m-d H:i:s', time() + $responseData['expires_in']);
                }
                $this->access_token = $responseData['access_token'];
                $responseData['ma'] = '';
                $this->writeTokens($responseData);
                $this->ameiseLogStatus && \Helper::log('token_generate', 'Token file created successfully.');
                $this->userInfo();
            } else {
                unlink($filePath);
                $this->ameiseLogStatus && \Helper::log('token_generate', 'Token request failed with status code: ' . $response->getStatusCode());
                $errorResponse = json_decode($response->getBody(), true);
                $this->ameiseLogStatus && \Helper::log('token_generate', 'Error response:' . json_encode($errorResponse));
            }
        } catch (Exception $e) {
            if ($this->refreshRequestRequiresReauthentication($e)) {
                $this->ameiseLogStatus && \Helper::log('token_generate', 'Refresh token is no longer valid. New authentication is required.');
                $this->disconnectAmeise();
                return json_encode(['error' => 'redirect', 'url' => $this->getAuthUrl()]);
            }
            $this->ameiseLogStatus && \Helper::logException($e, 'token_generate');
        }
    }

    public function userInfo()
    {
        try {
            $tokens = $this->readTokens();
            $this->ameiseLogStatus && \Helper::log(
                'user_info',
                'Sending a userinfo request with access token fingerprint: ' . $this->tokenFingerprint($this->access_token)
            );
            $client = new Client();
            $response = $client->get($this->url . '/userinfo', [
                'timeout' => self::AUTH_REQUEST_TIMEOUT,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->access_token,
                    'Content-Type' => 'application/json',
                ]
            ]);
            $this->ameiseLogStatus && \Helper::log('user_info', 'Userinfo request response data: ' . $response->getStatusCode());
            if ($response->getStatusCode() === 200) {
                $responseData = json_decode($response->getBody(), true);
                $tokens->ma = $responseData['sub'];
                $this->writeTokens($tokens);
            } elseif ($response->getStatusCode() === 401) {
                $this->disconnectAmeise();
            } else {
                $errorResponse = json_decode($response->getBody(), true);
                $this->ameiseLogStatus && \Helper::log('user_info', 'User info request failed with status code: ' . $response->getStatusCode());
                $this->ameiseLogStatus && \Helper::log('user_info', 'Error response:' . json_encode($errorResponse));
            }
            $this->ameiseLogStatus && \Helper::log('user_info', 'User info request completed.');
            return $responseData ?? null;
        } catch (Exception $e) {
            $this->ameiseLogStatus && \Helper::logException($e, 'user_info');
            if ($e->getCode() === 401) {
                $this->ameiseLogStatus && \Helper::log('user_info', 'Received unauthorized while loading user info. Trying token refresh.');
                if (!$this->refreshAccessTokenFromFile()) {
                    $this->disconnectAmeise();
                }
            }
        }
    }

    private function refreshRequestRequiresReauthentication(Exception $e): bool
    {
        if ($e->getResponse() === null) {
            return false;
        }

        $responseData = json_decode((string) $e->getResponse()->getBody(), true);
        $error = $responseData['error'] ?? null;

        return in_array($error, ['invalid_grant', 'invalid_token', 'unauthorized_client'], true);
    }

    private function refreshAccessTokenFromFile(): bool
    {
        $filePath = storage_path($this->file);
        if (!file_exists($filePath)) {
            return false;
        }

        $tokens = $this->readTokens();
        if (empty($tokens->refresh_token)) {
            return false;
        }

        $this->refresh_token = $tokens->refresh_token;
        $result = $this->createTokenFile();

        return empty($result);
    }

    public function getMa()
    {
        return $this->ma;
    }

    private function tokenFingerprint(?string $token): string
    {
        if (empty($token)) {
            return '[empty]';
        }

        return 'sha256:' . substr(hash('sha256', $token), 0, 12);
    }
}

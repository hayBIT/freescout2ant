<?php

namespace Modules\AmeiseModule\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException as Exception;
use Modules\AmeiseModule\Services\Concerns\SanitizesLogs;

class CrmApiClient
{
    use SanitizesLogs;

    private const MAX_SUBJECT_LENGTH = 128;

    private $base_url;
    private $tokenService;
    private $ameiseLogStatus;
    private $client;
    private $lastArchiveEntryId;
    private $lastArchiveResponseMeta = [];
    private $lastArchiveError;
    private $lastArchiveErrorIsConnection = false;

    public function __construct(TokenService $tokenService)
    {
        $this->tokenService = $tokenService;
        $this->base_url = (config('ameisemodule.ameise_mode') == 'test' ? 'https://mitarbeiterwebservice-maklerinfo.inte.dionera.dev/service/bd/employee/1.0/rest/' : 'https://mitarbeiterwebservice.maklerinfo.biz/service/bd/employee/1.0/rest/');
        $this->ameiseLogStatus = config('ameisemodule.ameise_log_status');
        $this->client = new Client();
    }

    private function getAccessToken()
    {
        return $this->tokenService->getAccessToken();
    }

    private function checkTokenError()
    {
        $result = $this->getAccessToken();
        if ($result && ($resultArray = json_decode($result, true)) && isset($resultArray['error'])) {
            return $resultArray;
        }
        return null;
    }

    private function apiGet($path, $logContext, array $options = [], $errorReturn = [], $useBaseOnly = false)
    {
        try {
            $tokenError = $this->checkTokenError();
            if ($tokenError) {
                return $tokenError;
            }
            $url = $useBaseOnly ? $this->base_url . $path : $this->maUrl($path);
            $this->ameiseLogStatus && \Helper::log($logContext, 'Sending GET request to: ' . $url);
            $requestOptions = array_merge([
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getAccessToken(),
                ],
            ], $options);
            $response = $this->client->get($url, $requestOptions);
            $this->ameiseLogStatus && \Helper::log($logContext, 'Response status: ' . $response->getStatusCode());
            if ($response->getStatusCode() === 200) {
                return json_decode($response->getBody(), true);
            } elseif ($response->getStatusCode() === 401) {
                $this->tokenService->disconnectAmeise();
            } else {
                $errorResponse = json_decode($response->getBody(), true);
                $this->ameiseLogStatus && \Helper::log($logContext, 'Request failed with status code: ' . $response->getStatusCode());
                $this->ameiseLogStatus && \Helper::log(
                    $logContext,
                    'Error response: ' . json_encode($this->sanitizeLogData($errorResponse))
                );
            }
            $this->ameiseLogStatus && \Helper::log($logContext, 'Request completed.');
        } catch (Exception $e) {
            $this->ameiseLogStatus && \Helper::logException($e, $logContext);
            if ($e->getCode() === 401) {
                $this->tokenService->disconnectAmeise();
            }
            if ($e->getResponse() !== null) {
                $body = (string) $e->getResponse()->getBody();
                $this->ameiseLogStatus && \Helper::log($logContext, 'Error body: ' . $this->sanitizeLogText($body));
            }
            return $errorReturn;
        }
        return [];
    }

    private function apiPost($path, $logContext, array $options = [], $errorReturn = [], $useBaseOnly = false)
    {
        try {
            $tokenError = $this->checkTokenError();
            if ($tokenError) {
                return $tokenError;
            }
            $url = $useBaseOnly ? $this->base_url . $path : $this->maUrl($path);
            $this->ameiseLogStatus && \Helper::log($logContext, 'Sending POST request to: ' . $url);
            $requestOptions = array_merge([
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getAccessToken(),
                ],
            ], $options);
            $response = $this->client->post($url, $requestOptions);
            $this->ameiseLogStatus && \Helper::log($logContext, 'Response status: ' . $response->getStatusCode());
            if ($response->getStatusCode() === 200) {
                return json_decode($response->getBody(), true);
            } elseif ($response->getStatusCode() === 401) {
                $this->tokenService->disconnectAmeise();
            } else {
                $errorResponse = json_decode($response->getBody(), true);
                $this->ameiseLogStatus && \Helper::log($logContext, 'Request failed with status code: ' . $response->getStatusCode());
                $this->ameiseLogStatus && \Helper::log(
                    $logContext,
                    'Error response: ' . json_encode($this->sanitizeLogData($errorResponse))
                );
            }
            $this->ameiseLogStatus && \Helper::log($logContext, 'Request completed.');
        } catch (Exception $e) {
            $this->ameiseLogStatus && \Helper::logException($e, $logContext);
            if ($e->getCode() === 401) {
                $this->tokenService->disconnectAmeise();
            }
            if ($e->getResponse() !== null) {
                $body = (string) $e->getResponse()->getBody();
                $this->ameiseLogStatus && \Helper::log($logContext, 'Error body: ' . $this->sanitizeLogText($body));
            }
            return $errorReturn;
        }
        return [];
    }

    private function maUrl($path)
    {
        return $this->base_url . $this->tokenService->getMa() . '/' . $path;
    }

    public function fetchUserByIdOrName($data)
    {
        $searchQuery = rawurlencode($data);
        return $this->apiGet(
            'kunden/_search?q=' . $searchQuery,
            'fetch_user_id_name'
        );
    }

    public function fetchUserDetail($id, $endPoints)
    {
        return $this->apiGet(
            'kunden/' . $id . '/' . $endPoints,
            'user_end_points'
        );
    }

    public function fetchUserByEmail($email)
    {
        $response = $this->apiPost(
            'kunden/_search',
            'fetch_user_email',
            ['json' => ['mail' => $email]]
        );

        if (!empty($response)) {
            return $response;
        }

        return $this->apiGet(
            'kunden/_search',
            'fetch_user_email_fallback',
            ['query' => ['mail' => $email]]
        );
    }

    public function getContracts($customerId)
    {
        return $this->apiGet(
            'kunden/' . $customerId . '/vertraege',
            'get_contracts',
            [],
            ['error' => 'redirect', 'url' => $this->tokenService->getAuthUrl()]
        );
    }

    public function getContactEndPoints($end_points)
    {
        return $this->apiGet(
            $end_points,
            'contracts_end_points',
            [],
            [],
            true
        );
    }

    public function archiveConversation($data)
    {
        $this->lastArchiveEntryId = null;
        $this->lastArchiveResponseMeta = [];
        $this->lastArchiveError = null;
        $this->lastArchiveErrorIsConnection = false;
        try {
            $tokenError = $this->checkTokenError();
            if ($tokenError) {
                $this->ameiseLogStatus && \Helper::log('conversation_archive', 'Archive conversation skipped because token contains an error.');
                $this->rememberArchiveError(__('Keine gültige Verbindung zur Ameise – bitte neu verbinden.'), true);
                return false;
            }
            $this->ameiseLogStatus && \Helper::log('conversation_archive', 'Archive conversation request called.');
            $subject = isset($data['subject']) ? trim((string) $data['subject']) : '';
            if ($subject === '') {
                $subject = '(Kein Betreff)';
            }
            $headers = [
                'X-Dio-Betreff' =>  $this->limitSubjectHeader($subject),
                'x-dio-metadaten' =>  json_encode($data['x-dio-metadaten']),
                'X-Dio-Typ' => $data['type'],
                'Content-Type' => $data['Content-Type'] ??  'text/plain; charset="utf-8"',
                'X-Dio-Zuordnungen' =>  json_encode($data['X-Dio-Zuordnungen']),
                'X-Dio-Datum' =>  $data['X-Dio-Datum'],
                'Authorization' => 'Bearer ' . $this->getAccessToken(),
            ];
            $response = $this->client->request('POST', $this->maUrl('archiveintraege'), [
                'headers' => $headers,
                'body' => $data['body'],
            ]);
            $this->ameiseLogStatus && \Helper::log('conversation_archive', 'Response status: ' . $response->getStatusCode());
            if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
                $this->rememberArchiveResponse($response);
                return true;
            } elseif ($response->getStatusCode() === 401) {
                $this->tokenService->disconnectAmeise();
                $this->rememberArchiveError('HTTP 401: ' . __('Anmeldung bei der Ameise abgelaufen – bitte neu verbinden.'), true);
            } else {
                $this->rememberArchiveError('HTTP ' . $response->getStatusCode() . ': ' . $this->sanitizeLogText((string) $response->getBody()));
                $errorResponse = json_decode($response->getBody(), true);
                $this->ameiseLogStatus && \Helper::log('conversation_archive', 'Request failed with status code: ' . $response->getStatusCode());
                $this->ameiseLogStatus && \Helper::log(
                    'conversation_archive',
                    'Error response: ' . json_encode($this->sanitizeLogData($errorResponse))
                );
            }
        } catch (Exception $e) {
            $body = $e->getResponse() !== null ? (string) $e->getResponse()->getBody() : '';
            if ($e->getResponse() !== null) {
                $status = $e->getResponse()->getStatusCode();
                $this->rememberArchiveError(
                    'HTTP ' . $status . ': ' . ($body !== '' ? $this->sanitizeLogText($body) : $e->getMessage()),
                    $status === 401
                );
            } else {
                // Netzwerkfehler, Timeout: zählt als Versuch, die Wiederholung
                // mit wachsendem Abstand überbrückt einen Ausfall.
                $this->rememberArchiveError($e->getMessage());
            }
            $this->ameiseLogStatus && \Helper::log('conversation_archive', 'Error body: ' . $this->sanitizeLogText($body));
            $this->ameiseLogStatus && \Helper::logException($e, 'conversation_archive');
            if ($e->getCode() === 401) {
                $this->tokenService->disconnectAmeise();
            }
        }
        return false;
    }


    /**
     * Grund, warum die letzte Archivierung gescheitert ist (Status und Antwort
     * der Ameise bzw. die Fehlermeldung), oder null.
     */
    public function getLastArchiveError()
    {
        return $this->lastArchiveError;
    }

    /**
     * Lag es an der Verbindung (Token fehlt oder abgelaufen) und nicht am
     * Eintrag selbst? Dann zählt der Fehlschlag nicht als Versuch.
     */
    public function lastArchiveErrorIsConnection(): bool
    {
        return $this->lastArchiveErrorIsConnection;
    }

    private function rememberArchiveError(string $message, bool $isConnection = false)
    {
        $this->lastArchiveError = mb_substr($message, 0, 1000);
        $this->lastArchiveErrorIsConnection = $isConnection;
    }

    /**
     * ID des zuletzt angelegten Archiveintrags, sofern die Ameise eine geliefert hat.
     * Grundlage dafür, den Eintrag später über die Archive-API zu bearbeiten.
     */
    public function getLastArchiveEntryId()
    {
        return $this->lastArchiveEntryId;
    }

    /**
     * Status, Header und Body-Anfang der letzten Archivierung — für die Diagnose,
     * in welcher Form die Ameise die ID zurückgibt.
     */
    public function getLastArchiveResponseMeta(): array
    {
        return $this->lastArchiveResponseMeta;
    }

    private function rememberArchiveResponse($response)
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }
        $body = (string) $response->getBody();

        $this->lastArchiveResponseMeta = [
            'status' => $response->getStatusCode(),
            'headers' => $this->sanitizeLogData($headers),
            'body' => $this->sanitizeLogText(mb_substr($body, 0, 2000)),
        ];
        $this->lastArchiveEntryId = $this->extractArchiveEntryId($headers, $body);

        if ($this->ameiseLogStatus) {
            \Helper::log('conversation_archive', 'Response headers: ' . json_encode($this->lastArchiveResponseMeta['headers']));
            \Helper::log('conversation_archive', 'Response body: ' . $this->lastArchiveResponseMeta['body']);
            \Helper::log('conversation_archive', 'Erkannte Archiveintrags-ID: ' . ($this->lastArchiveEntryId ?? '—'));
        }
    }

    /**
     * Die Ameise dokumentiert nicht, wie sie die ID der Archivierung zurückgibt.
     * Deshalb der Reihe nach: Location-Header, ID-artige Header, JSON-Body, blanker Body.
     */
    private function extractArchiveEntryId(array $headers, string $body)
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Location') === 0) {
                $path = parse_url(trim($value), PHP_URL_PATH) ?: trim($value);
                $segment = basename(rtrim($path, '/'));
                // Zeigt der Header nur auf die Sammlung, steht dort kein Eintrag.
                if (strcasecmp($segment, 'archiveintraege') !== 0 && $this->looksLikeId($segment)) {
                    return $segment;
                }
            }
        }

        foreach ($headers as $name => $value) {
            if (stripos($name, 'id') !== false && $this->looksLikeId(trim($value))) {
                return trim($value);
            }
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            foreach (['id', 'Id', 'archiveEntryId', 'archiveApiId', 'legacyId', 'ArchiveintragId'] as $key) {
                if (isset($decoded[$key]) && $this->looksLikeId((string) $decoded[$key])) {
                    return (string) $decoded[$key];
                }
            }
        }

        $trimmed = trim($body);
        return $this->looksLikeId($trimmed) ? $trimmed : null;
    }

    private function looksLikeId($value): bool
    {
        return is_string($value)
            && $value !== ''
            && strlen($value) <= 64
            && (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_]*$/', $value);
    }

    private function limitSubjectHeader(string $subject): string
    {
        if (mb_strlen($subject) <= self::MAX_SUBJECT_LENGTH) {
            return $subject;
        }

        return mb_substr($subject, 0, self::MAX_SUBJECT_LENGTH);
    }
}

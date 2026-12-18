<?php

namespace Modules\AmeiseModule\Services;

/**
 * Kundenvorschlag in der Seitenleiste: Solange eine Konversation keinem
 * Ameise-Kunden zugeordnet ist, sucht das Modul den Kunden über die
 * E-Mail-Adresse und über Kundennummern im Text — dieselbe Suche wie im
 * Archivierungsdialog — und bietet ihn zum Archivieren mit einem Klick an.
 */
class CustomerSuggestion
{
    const OPTION_ENABLED = 'ameise_customer_suggestion';

    const REASON_EMAIL = 'email';
    const REASON_NUMBER = 'number';

    /**
     * So lange gilt ein Suchergebnis je Benutzer und Konversation. Wer die
     * Konversation erneut öffnet, löst keine neuen API-Aufrufe aus.
     */
    const CACHE_MINUTES = 10;

    public static function isEnabled(): bool
    {
        try {
            if (class_exists('\App\Option')) {
                return (bool) (int) \App\Option::get(self::OPTION_ENABLED, 1);
            }
        } catch (\Throwable $e) {
            // Ohne Datenbank gilt der Standard.
        }

        return true;
    }

    public static function cacheKey($userId, $conversationId): string
    {
        return 'ameise_suggestion_' . (int) $userId . '_' . (int) $conversationId;
    }

    /**
     * Sucht die Ameise-Kunden einer Konversation über die E-Mail-Adresse und
     * über Kundennummern in Betreff und Text — dieselbe Suche wie im
     * Archivierungsdialog.
     *
     * @param object $apiClient CrmApiClient (fetchUserByEmail, fetchUserByIdOrName)
     * @param object $conversation Konversation mit geladenen Threads
     *
     * @return array Zusammengeführte Kunden (siehe merge()) oder bei einer
     *               abgelaufenen Verbindung die Antwort mit 'error' und 'url'
     */
    public static function search($apiClient, $conversation): array
    {
        $groups = [];
        if (!empty($conversation->customer_email)) {
            $response = $apiClient->fetchUserByEmail($conversation->customer_email);
            if (isset($response['error']) && isset($response['url'])) {
                return $response;
            }
            $groups[self::REASON_EMAIL][] = $response;
        }
        foreach (self::extractCustomerNumbersFromConversation($conversation) as $customerNumber) {
            $response = $apiClient->fetchUserByIdOrName($customerNumber);
            if (isset($response['error']) && isset($response['url'])) {
                return $response;
            }
            $groups[self::REASON_NUMBER][] = $response;
        }

        return self::merge($groups);
    }

    /**
     * Alle Kundennummern aus Betreff und Texten der Konversation, jede einmal.
     */
    public static function extractCustomerNumbersFromConversation($conversation): array
    {
        $searchableTexts = [];
        if (!empty($conversation->subject)) {
            $searchableTexts[] = $conversation->subject;
        }

        foreach ($conversation->threads ?? [] as $thread) {
            if (!empty($thread->body)) {
                $searchableTexts[] = $thread->body;
            }
        }

        $customerNumbers = [];
        foreach ($searchableTexts as $text) {
            $customerNumbers = array_merge($customerNumbers, self::extractCustomerNumbers((string) $text));
        }

        return array_values(array_unique($customerNumbers));
    }

    /**
     * Kundennummern (10 Stellen, beginnend mit 5) in einem Text.
     */
    public static function extractCustomerNumbers(string $text): array
    {
        $decodedText = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        $decodedUrlText = rawurldecode($decodedText);
        $plainText = strip_tags($decodedText);

        // Search both the rendered text and the original HTML so customer numbers
        // in signatures, hidden spans, or link attributes (for example kid=...)
        // are detected.
        $searchableText = implode(' ', array_unique([
            $text,
            $decodedText,
            $decodedUrlText,
            $plainText,
        ]));

        if (preg_match_all('/(?<!\d)5\d{9}(?!\d)/', $searchableText, $matches) > 0) {
            return array_values(array_unique($matches[0]));
        }

        return [];
    }

    /**
     * Führt die Treffer der einzelnen Suchen zusammen: jeder Kunde einmal,
     * mit den Gründen, warum er gefunden wurde.
     *
     * @param array<string, array<int, mixed>> $groups Grund => Liste von API-Antworten
     *
     * @return array<int, array> Kundendatensätze der API, ergänzt um 'reasons'
     */
    public static function merge(array $groups): array
    {
        $customers = [];
        foreach ($groups as $reason => $responses) {
            foreach ($responses as $response) {
                if (!is_array($response)) {
                    continue;
                }
                foreach ($response as $customer) {
                    if (!is_array($customer) || !isset($customer['Id'])) {
                        continue;
                    }
                    $id = (string) $customer['Id'];
                    if (!isset($customers[$id])) {
                        $customers[$id] = $customer + ['reasons' => []];
                    }
                    if (!in_array($reason, $customers[$id]['reasons'], true)) {
                        $customers[$id]['reasons'][] = $reason;
                    }
                }
            }
        }

        return array_values($customers);
    }
}

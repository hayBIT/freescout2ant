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

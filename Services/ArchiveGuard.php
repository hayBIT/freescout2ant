<?php

namespace Modules\AmeiseModule\Services;

use Modules\AmeiseModule\Entities\CrmArchive;

/**
 * Sperre beim Schließen: Hat die Kundensuche zu einer Konversation einen
 * Ameise-Kunden gefunden und ist sie noch nicht archiviert, lässt FreeScout
 * sie erst schließen, wenn archiviert wurde oder jemand das Schließen ohne
 * Archivierung begründet. Spam und Nachrichten ohne Kundenbezug haben keinen
 * Treffer und bleiben frei. Ebenso Konversationen, die ein Workflow schon
 * einem Kunden zugeordnet hat (vorbereiteter Historieneintrag).
 *
 * Kann die Ameise nicht antworten, wird nicht gesperrt: Eine Störung dort
 * darf den Support nicht aufhalten.
 */
class ArchiveGuard
{
    const OPTION_ENABLED = 'ameise_archive_guard';

    /** Status „Geschlossen“ in FreeScout (Conversation::STATUS_CLOSED). */
    const STATUS_CLOSED = 3;

    /** So lange gilt „Kunde gefunden“ für eine Konversation. */
    const HITS_MINUTES = 10080; // 7 Tage

    /**
     * So lange gilt „kein Kunde gefunden“. Kurz, weil die API bei einer
     * Störung ebenfalls keine Treffer liefert.
     */
    const NO_HITS_MINUTES = 10;

    /** So lange gilt eine begründete Ausnahme. */
    const OVERRIDE_MINUTES = 43200; // 30 Tage

    /**
     * Höchstens so viele Konversationen ohne bekanntes Suchergebnis werden je
     * Anfrage in der Ameise nachgeschlagen — sonst würde das Schließen vieler
     * Konversationen aus der Liste minutenlang dauern. Was darüber hinausgeht,
     * wird nicht gesperrt.
     */
    const MAX_LOOKUPS = 10;

    const REASON_MIN_LENGTH = 3;
    const REASON_MAX_LENGTH = 500;

    /** @var callable|null fn($conversation): array — siehe CustomerSuggestion::search() */
    private $searcher;

    /** @var object get($key), put($key, $value, $minutes) */
    private $store;

    /** @var SenderExclusion */
    private $senderExclusion;

    public function __construct(?callable $searcher = null, $store = null, ?SenderExclusion $senderExclusion = null)
    {
        $this->searcher = $searcher;
        $this->store = $store ?? self::defaultStore();
        $this->senderExclusion = $senderExclusion ?? new SenderExclusion();
    }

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

    public static function hitsKey($conversationId): string
    {
        return 'ameise_guard_hits_' . (int) $conversationId;
    }

    public static function overrideKey($conversationId): string
    {
        return 'ameise_guard_override_' . (int) $conversationId;
    }

    /**
     * Welche Konversationen eine Anfrage an conversations.ajax schließen würde.
     * Andere Aktionen und andere Status gehen die Sperre nichts an.
     *
     * @return int[]
     */
    public static function closingConversationIds(array $inputs): array
    {
        $action = $inputs['action'] ?? '';
        if (!in_array($action, ['conversation_change_status', 'bulk_conversation_change_status', 'send_reply'], true)) {
            return [];
        }
        if (!isset($inputs['status']) || !is_scalar($inputs['status']) || (string) (int) $inputs['status'] !== (string) $inputs['status']
            || (int) $inputs['status'] !== self::STATUS_CLOSED
        ) {
            return [];
        }

        $ids = [];
        foreach ((array) ($inputs['conversation_id'] ?? []) as $id) {
            if (is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }
        // Antworten gehören zu genau einer Konversation; eine neue Konversation
        // (ohne ID) hat noch keinen Kundenvorschlag.
        if ($action !== 'bulk_conversation_change_status' && count($ids) > 1) {
            return [];
        }

        return array_values($ids);
    }

    /**
     * Merkt sich das Ergebnis der Kundensuche, damit das Schließen keine
     * erneute Suche braucht. Aufgerufen vom Kundenvorschlag der Seitenleiste.
     */
    public static function rememberHits($conversationId, int $count, $store = null): void
    {
        $store = $store ?? self::defaultStore();
        $store->put(self::hitsKey($conversationId), $count, $count > 0 ? self::HITS_MINUTES : self::NO_HITS_MINUTES);
    }

    /**
     * Die Konversationen, die nicht geschlossen werden dürfen.
     *
     * @param iterable $conversations Konversationen mit geladenen Threads
     *
     * @return array Teilmenge von $conversations
     */
    public function blocked($conversations): array
    {
        $lookups = 0;
        $blocked = [];
        foreach ($conversations as $conversation) {
            if ($this->isBlocked($conversation, $lookups)) {
                $blocked[] = $conversation;
            }
        }

        return $blocked;
    }

    private function isBlocked($conversation, int &$lookups): bool
    {
        // Schon geschlossen: Notizen oder Antworten mit Status „Geschlossen“
        // ändern nichts mehr.
        if ((int) $conversation->status === self::STATUS_CLOSED) {
            return false;
        }
        if ($this->store->get(self::overrideKey($conversation->id))) {
            return false;
        }
        if (CrmArchive::where('conversation_id', $conversation->id)->exists()) {
            return false;
        }
        if ($this->senderExclusion->getExcludedSender($conversation) !== null) {
            return false;
        }
        if (self::hasPreparedArchiveEntry($conversation)) {
            return false;
        }

        $hits = $this->store->get(self::hitsKey($conversation->id));
        if ($hits === null) {
            if (!$this->searcher || $lookups >= self::MAX_LOOKUPS) {
                return false;
            }
            $lookups++;
            try {
                $result = call_user_func($this->searcher, $conversation);
            } catch (\Throwable $e) {
                \Helper::log('conversation_archive', 'Kundensuche für die Sperre beim Schließen fehlgeschlagen (conversation_id: '
                    . $conversation->id . '): ' . $e->getMessage());

                return false;
            }
            // Verbindung abgelaufen: nicht sperren und nichts merken.
            if (!is_array($result) || isset($result['error'])) {
                return false;
            }
            $hits = count($result);
            self::rememberHits($conversation->id, $hits, $this->store);
        }

        return (int) $hits > 0;
    }

    /**
     * Hat ein Workflow (z. B. die Anrufnotizen) die Konversation schon einem
     * Kunden zugeordnet? Erkennbar am Link auf den vorbereiteten
     * Historieneintrag in einer Notiz (`Job_archiveintrag=`). Ohne erkannten
     * Kunden enthält die Konversation den Link nicht und wird weiter geprüft.
     */
    public static function hasPreparedArchiveEntry($conversation): bool
    {
        try {
            foreach ($conversation->threads ?? [] as $thread) {
                if ((int) $thread->type === \App\Thread::TYPE_NOTE
                    && preg_match('/[?&](?:amp;)?Job_archiveintrag=[^&"\'\s<]+/i', (string) ($thread->body ?? ''))
                ) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // Im Zweifel wie bisher prüfen.
        }

        return false;
    }

    /**
     * Schließen ohne Archivierung: merkt sich die Ausnahme und hält die
     * Begründung als Notiz in der Konversation fest.
     */
    public function override($conversation, $user, string $reason): void
    {
        $this->store->put(self::overrideKey($conversation->id), (int) ($user->id ?? 0), self::OVERRIDE_MINUTES);

        \Helper::log('conversation_archive', 'Schließen ohne Archivierung erlaubt (conversation_id: ' . $conversation->id
            . ', user_id: ' . ($user->id ?? '') . ')');

        $body = htmlspecialchars(__('Ohne Archivierung in der Ameise geschlossen. Begründung:'), ENT_QUOTES, 'UTF-8')
            . '<br>' . nl2br(htmlspecialchars($reason, ENT_QUOTES, 'UTF-8'));

        try {
            // FreeScout: Thread::create($conversation, $type, $body, $data).
            if (method_exists(\App\Thread::class, 'create')) {
                \App\Thread::create($conversation, \App\Thread::TYPE_NOTE, $body, [
                    'user_id' => $conversation->user_id,
                    'created_by_user_id' => $user->id ?? null,
                    'source_via' => defined('App\Thread::PERSON_USER') ? \App\Thread::PERSON_USER : 2,
                    'source_type' => defined('App\Thread::SOURCE_TYPE_WEB') ? \App\Thread::SOURCE_TYPE_WEB : 2,
                ]);
            }
        } catch (\Throwable $e) {
            \Helper::log('conversation_archive', 'Notiz zum Schließen ohne Archivierung nicht angelegt (conversation_id: '
                . $conversation->id . '): ' . $e->getMessage());
        }
    }

    /**
     * Prüft die Begründung; liefert die bereinigte Fassung oder null.
     */
    public static function normalizeReason($reason): ?string
    {
        if (!is_string($reason)) {
            return null;
        }
        $reason = trim(preg_replace('/[^\P{C}\n\t]/u', '', $reason) ?? '');
        $length = function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason);
        if ($length < self::REASON_MIN_LENGTH || $length > self::REASON_MAX_LENGTH) {
            return null;
        }

        return $reason;
    }

    private static function defaultStore()
    {
        return new class {
            public function get($key)
            {
                return \Illuminate\Support\Facades\Cache::get($key);
            }

            public function put($key, $value, $minutes)
            {
                // Laravel 5.5 erwartet Minuten, ab 5.8 Sekunden — ein
                // Zeitpunkt gilt in beiden.
                \Illuminate\Support\Facades\Cache::put($key, $value, now()->addMinutes($minutes));
            }
        };
    }
}

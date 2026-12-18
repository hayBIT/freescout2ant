<?php

namespace Modules\AmeiseModule\Http\Middleware;

use App\Conversation;
use Closure;
use Modules\AmeiseModule\Services\ArchiveGuard;
use Modules\AmeiseModule\Services\CrmApiClient;
use Modules\AmeiseModule\Services\CustomerSuggestion;
use Modules\AmeiseModule\Services\TokenService;

/**
 * Hängt vor FreeScouts conversations.ajax und hält Anfragen an, die eine
 * Konversation mit Kundenvorschlag schließen würden, bevor sie archiviert ist:
 * Statuswechsel, Statuswechsel mehrerer Konversationen aus der Liste und
 * Antworten oder Notizen mit dem Status „Geschlossen“.
 *
 * Die Antwort hat das Format, in dem FreeScout Fehler meldet; suggestion.js
 * erkennt sie am Schlüssel ameise_guard und bietet Archivieren oder eine
 * begründete Ausnahme an.
 */
class ArchiveGuardMiddleware
{
    const ROUTE = 'conversations.ajax';

    public function handle($request, Closure $next)
    {
        try {
            $response = $this->check($request);
        } catch (\Throwable $e) {
            // Ein Fehler in der Prüfung darf das Schließen nicht verhindern.
            \Helper::log('conversation_archive', 'Sperre beim Schließen übersprungen: ' . $e->getMessage());
            $response = null;
        }

        return $response ?? $next($request);
    }

    /**
     * @return mixed|null Antwort, wenn gesperrt wird, sonst null
     */
    public function check($request, ?ArchiveGuard $guard = null)
    {
        if (!$request->isMethod('post')) {
            return null;
        }
        $route = $request->route();
        if (!$route || !method_exists($route, 'getName') || $route->getName() !== self::ROUTE) {
            return null;
        }

        $ids = ArchiveGuard::closingConversationIds($request->all());
        if (!$ids || !ArchiveGuard::isEnabled()) {
            return null;
        }

        // Nur für Benutzer mit Ameise-Verbindung: Wer nicht verbunden ist,
        // kann auch nicht archivieren.
        $user = auth()->user();
        if (!$user || !TokenService::isConnected($user->id)) {
            return null;
        }

        $conversations = Conversation::with('threads')->whereIn('id', $ids)->get()->filter(function ($conversation) use ($user) {
            return !method_exists($user, 'can') || $user->can('update', $conversation);
        });
        if ($conversations->isEmpty()) {
            return null;
        }

        $guard = $guard ?? new ArchiveGuard(function ($conversation) use ($user) {
            return CustomerSuggestion::search(new CrmApiClient(new TokenService('', $user->id)), $conversation);
        });
        $blocked = $guard->blocked($conversations);
        if (!$blocked) {
            return null;
        }

        return response()->json(self::payload($blocked, count($conversations)));
    }

    public static function payload(array $blocked, int $total): array
    {
        $list = [];
        foreach ($blocked as $conversation) {
            $list[] = [
                'id' => (int) $conversation->id,
                'number' => (string) ($conversation->number ?? $conversation->id),
                'subject' => (string) ($conversation->subject ?? ''),
                'url' => method_exists($conversation, 'url') ? $conversation->url() : '',
            ];
        }

        $msg = $total > 1
            ? __('Bitte zuerst in der Ameise archivieren: :count der gewählten Konversationen haben einen Kundenvorschlag.', ['count' => count($list)])
            : __('Bitte zuerst in der Ameise archivieren: Zu dieser Konversation wurde ein Kunde gefunden.');

        return [
            'status' => 'error',
            'msg' => $msg,
            'ameise_guard' => ['conversations' => $list],
        ];
    }
}

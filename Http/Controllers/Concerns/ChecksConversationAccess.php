<?php

namespace Modules\AmeiseModule\Http\Controllers\Concerns;

use App\Conversation;

/**
 * Zugriff auf eine Konversation hat nur, wer sie in FreeScout sehen darf —
 * also Zugriff auf ihre Mailbox hat. Ohne diese Prüfung könnte jeder
 * angemeldete Benutzer über die ID fremde Konversationen archivieren oder
 * deren Zuordnungen auslesen.
 */
trait ChecksConversationAccess
{
    protected function mayAccessConversation(?Conversation $conversation): bool
    {
        $user = auth()->user();
        if (!$user || !$conversation) {
            return false;
        }

        if (method_exists($user, 'can') && $user->can('view', $conversation)) {
            return true;
        }

        return method_exists($user, 'hasAccessToMailbox')
            ? (bool) $user->hasAccessToMailbox($conversation->mailbox_id)
            : false;
    }

    /**
     * Die Konversation, sofern sie existiert und der Benutzer sie sehen darf.
     * Beides wird bewusst nicht unterschieden, damit sich über die Antwort
     * nicht ermitteln lässt, welche IDs es gibt.
     */
    protected function findAccessibleConversation($id, array $with = []): ?Conversation
    {
        if (empty($id) || !is_numeric($id)) {
            return null;
        }

        $query = Conversation::query();
        if (!empty($with)) {
            $query->with($with);
        }
        $conversation = $query->find((int) $id);

        return $this->mayAccessConversation($conversation) ? $conversation : null;
    }
}

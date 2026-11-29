<?php

namespace Modules\AmeiseModule\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\AmeiseModule\Services\ArchiveFailureTracker;

/**
 * Aktionen der Statusübersicht unter Einstellungen → Ameise.
 */
class StatusController extends Controller
{
    /**
     * Setzt einen oder alle Fehlversuche zurück. Der Cron greift die Threads
     * im nächsten Lauf (spätestens nach fünf Minuten) wieder auf.
     */
    public function retryFailures(Request $request)
    {
        $user = auth()->user();
        if (!$user || !$user->isAdmin()) {
            abort(403);
        }

        $failureId = $request->input('failure_id');
        $count = (new ArchiveFailureTracker())->retry(is_numeric($failureId) ? (int) $failureId : null);

        \Session::flash(
            'flash_success_floating',
            __(':count fehlgeschlagene Archivierung(en) werden im nächsten Cron-Lauf erneut versucht.', ['count' => $count])
        );

        return redirect()->back();
    }
}

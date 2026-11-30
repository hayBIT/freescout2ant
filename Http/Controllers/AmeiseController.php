<?php

namespace Modules\AmeiseModule\Http\Controllers;

use App\Conversation;
use App\Thread;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Modules\AmeiseModule\Http\Controllers\Concerns\ChecksConversationAccess;
use Modules\AmeiseModule\Services\TokenService;
use Modules\AmeiseModule\Services\CrmApiClient;
use Modules\AmeiseModule\Services\ConversationArchiver;
use Modules\AmeiseModule\Services\ConversationLock;
use Modules\AmeiseModule\Services\CustomerSuggestion;
use Modules\AmeiseModule\Entities\CrmArchive;
use Modules\AmeiseModule\Entities\CrmArchiveThread;
use Modules\AmeiseModule\Entities\CrmArchiveEntry;

class AmeiseController extends Controller
{
    use ChecksConversationAccess;

    protected $tokenService;
    protected $apiClient;
    protected $archiver;

    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->tokenService = $this->tokenService ?? new TokenService('', auth()->user()->id);
            $this->apiClient = new CrmApiClient($this->tokenService);
            $this->archiver = new ConversationArchiver($this->apiClient);
            return $next($request);
        });

    }

    public function refreshToken()
    {
        $this->tokenService = $this->tokenService ?? new TokenService('', auth()->user()->id);
        $this->tokenService->getAccessToken();
        return response()->json(['status' => 'ok']);
    }
    /**
     *  @return Response Crm ajax controller.
     */
    public function ajax(Request $request)
    {
        $inputs = $request->all();
        switch ($request->action) {
            case 'crm_users_search':
                $results = [];
                if(!empty($inputs['new_conversation'])) {
                    $results = $this->getFSUsers($inputs);
                }
                return $this->getCrmUsers($inputs, $results);
                break;

            case 'get_contract':
                $response = $this->apiClient->getContracts($request->input('client_id'));
                if (isset($response['error']) && isset($response['url'])) {
                    return response()->json(['error' => 'Redirect', 'url' => $response['url']]);
                }
                $divisionResponse = $this->apiClient->getContactEndPoints('sparten');
                $statusResponse = $this->apiClient->getContactEndPoints('vertragsstatus');
                $groupedData = collect($response)->groupBy('Status')->map(function ($group) use ($divisionResponse, $statusResponse) {
                    return $group->map(function ($items) use ($divisionResponse, $statusResponse) {
                        $divisionKey = array_search($items['Sparte'], array_column($divisionResponse, 'Value'));
                        $statusKey = array_search($items['Status'], array_column($statusResponse, 'Value'));
                        $divisionText = ($divisionKey !== false) ? $divisionResponse[$divisionKey]['Text'] : null;
                        $statusText = ($statusKey !== false) ? $statusResponse[$statusKey]['Text'] : null;
                        return [
                            'id' => $items['Id'],
                            'Risiko' => $items['Risiko'],
                            'Versicherungsscheinnummer' => $items['Versicherungsscheinnummer'],
                            'Sparte' => $divisionText,
                            'key' => $statusText,
                        ];
                    });
                });
                return response()->json(['contracts' => $groupedData, 'divisions' => $divisionResponse]);
                break;
            case 'crm_suggest':
                return $this->suggestCustomers($inputs);

            case 'crm_conversation_archive':
                $conversation = $this->findAccessibleConversation(
                    $inputs['conversation_id'] ?? null,
                    ['threads.all_attachments']
                );
                if (!$conversation) {
                    return response()->json(['status' => false, 'message' => __('Konversation nicht gefunden.')]);
                }

                // Unter der Sperre der Konversation, damit ein gleichzeitig
                // laufender Cron-Job oder Hook dieselben Threads nicht ein
                // zweites Mal in die Ameise schreibt.
                $result = ConversationLock::run($conversation->id, function () use ($conversation, $inputs) {
                    return $this->archiveFromDialog($conversation, $inputs);
                }, 15);
                if ($result === false) {
                    return response()->json([
                        'status' => false,
                        'message' => __('Die Konversation wird gerade archiviert. Bitte in einem Moment erneut versuchen.'),
                    ]);
                }

                return $result;

        }

    }

    /**
     * Archiviert die Konversation aus dem Dialog heraus. Läuft unter
     * ConversationLock (siehe ajax()).
     */
    private function archiveFromDialog(Conversation $conversation, array $inputs)
    {
        $crm_archive = CrmArchive::where(
            ['conversation_id' => $conversation->id,
            'crm_user_id' => $inputs['customer_id']
            ])->first();

        $crm_user_id = $inputs['customer_id'];
        $contracts = json_decode($inputs['contracts'] ?? '', true);
        $divisions = json_decode($inputs['divisions_data'] ?? '', true);
        $scanOnly = $this->archiver->isScanOnly($conversation);

        // Erst archivieren, dann speichern: die Zuordnung darf in FreeScout
        // nur entstehen, wenn die Archivierung in der Ameise geklappt hat.
        $allArchived = true;
        $archivedThreadIds = [];
        $failedThreads = [];
        $excludedSenders = [];
        foreach($conversation->threads as $thread) {
            if ($crm_archive) {
                $isArchiveThread = CrmArchiveThread::where('crm_archive_id', $crm_archive->id)->where('thread_id',$thread->id)->first();
                if ($isArchiveThread) {
                    continue;
                }
            }
            if (!$this->archiver->shouldArchiveThread($conversation, $thread)) {
                continue;
            }
            // Absender, die in den Einstellungen ausgeschlossen sind,
            // werden nicht archiviert.
            $excludedSender = $this->archiver->getExcludedSender($conversation, $thread);
            if ($excludedSender !== null) {
                $excludedSenders[$excludedSender] = $excludedSender;
                continue;
            }
            $conversation_data = $this->archiver->createConversationData($conversation, $crm_user_id, $contracts, $divisions, $thread);
            $archived = $scanOnly ? true : $this->apiClient->archiveConversation($conversation_data);
            if ($archived && !$scanOnly) {
                $this->archiver->getRecorder()->recordThread(
                    $conversation,
                    $thread,
                    $conversation_data,
                    $this->apiClient->getLastArchiveEntryId(),
                    auth()->user()->id,
                    auth()->user()->timezone,
                    $crm_archive ? $crm_archive->id : null
                );
            }
            $attachmentsArchived = $archived ? $this->archiver->archiveConversationWithAttachments($thread, $conversation_data, null, $crm_archive ? $crm_archive->id : null) : false;
            if($archived && (!$scanOnly || $attachmentsArchived)) {
                $archivedThreadIds[] = $thread->id;
            } else {
                $allArchived = false;
                $failedThreads[$thread->id] = [
                    'error' => $archived
                        ? $this->archiver->getLastAttachmentError()
                        : $this->apiClient->getLastArchiveError(),
                    'connection' => $this->apiClient->lastArchiveErrorIsConnection(),
                ];
            }
        }
        $firstError = !empty($failedThreads) ? reset($failedThreads)['error'] : null;

        // Nichts konnte archiviert werden: weder eine neue Zuordnung anlegen
        // noch eine bestehende Zuordnung überschreiben.
        if (!$allArchived && empty($archivedThreadIds)) {
            \Helper::log(
                'conversation_archive',
                'Zuordnung nicht gespeichert, da die Archivierung fehlgeschlagen ist (conversation_id: '
                    . $conversation->id . ', crm_user_id: ' . $crm_user_id . ').'
            );

            return response()->json([
                'status' => false,
                'message' => __('Die Archivierung in der Ameise ist fehlgeschlagen. Die Zuordnung wurde nicht gespeichert.')
                    . ($firstError ? ' ' . __('Grund: :error', ['error' => $firstError]) : ''),
            ]);
        }

        // Es gab nur ausgeschlossene Absender: nichts archivieren, nichts
        // zuordnen - der Benutzer bekommt eine Mitteilung.
        if (empty($archivedThreadIds) && !empty($excludedSenders)) {
            \Helper::log(
                'conversation_archive',
                'Archivierung übersprungen, da die Absenderadresse ausgeschlossen ist ('
                    . implode(', ', $excludedSenders) . ', conversation_id: ' . $conversation->id . ').'
            );

            return response()->json([
                'status' => false,
                'notice' => __(
                    'Die Archivierung wurde übersprungen: Die Absenderadresse :sender ist in den Ameise-Einstellungen von der Archivierung ausgeschlossen.',
                    ['sender' => implode(', ', $excludedSenders)]
                ),
            ]);
        }

        if(!$crm_archive) {
            $crm_archive = new CrmArchive();
            $crm_archive->crm_user_id = $crm_user_id;
            $crm_archive->conversation_id = $conversation->id;
            $crm_archive->archived_by = auth()->user()->id;
        }
        $crm_archive->crm_user = $inputs['crm_user_data'] ?? null;
        $crm_archive->contracts = $inputs['contracts'] ?? null;
        $crm_archive->divisions = $inputs['divisions_data'] ?? null;
        $crm_archive->save();

        // Beim ersten Archivieren entsteht die Zuordnung erst hier.
        $this->archiver->getRecorder()->linkArchive($conversation->id, $crm_user_id, $crm_archive->id);

        $failures = $this->archiver->getFailureTracker();
        foreach ($archivedThreadIds as $archivedThreadId) {
            CrmArchiveThread::create(['crm_archive_id' => $crm_archive->id,'thread_id' => $archivedThreadId,'conversation_id'=> $conversation->id ]);
            $failures->clear($archivedThreadId, $crm_archive->id);
        }
        // Teilerfolg: Der Cron holt die übrigen Threads nach — mit Wartezeit
        // und Obergrenze, und mit sichtbarem Grund in den Einstellungen.
        foreach ($failedThreads as $failedThreadId => $failure) {
            $failures->record(
                $conversation->id,
                $failedThreadId,
                $crm_archive->id,
                auth()->user()->id,
                $failure['error'],
                !$failure['connection']
            );
        }

        $response = ['status' => $allArchived];
        if (!$allArchived) {
            // Teilerfolg: die bereits archivierten Threads bleiben zugeordnet.
            $response['message'] = __('Nicht alle Nachrichten konnten in der Ameise archiviert werden.')
                . ($firstError ? ' ' . __('Grund: :error', ['error' => $firstError]) : '');
        }
        $notices = [];
        if (!empty($excludedSenders)) {
            // Einzelne Nachrichten wurden wegen des Absenders übersprungen.
            $notices[] = __(
                'Nicht alle Nachrichten wurden archiviert: Die Absenderadresse :sender ist in den Ameise-Einstellungen von der Archivierung ausgeschlossen.',
                ['sender' => implode(', ', $excludedSenders)]
            );
        }
        // Die Nachricht ist archiviert, einzelne Anhänge aber nicht — ohne
        // diesen Hinweis bliebe das unbemerkt.
        $attachmentErrors = array_values(array_unique($this->archiver->getAttachmentErrors()));
        if (!empty($attachmentErrors)) {
            $notices[] = __('Nicht alle Anhänge wurden archiviert:') . ' ' . implode(' ', $attachmentErrors);
        }
        if (!empty($notices)) {
            $response['notice'] = implode(' ', $notices);
        }

        return response()->json($response);
    }

    public function getContracts($id)
    {
        if (!$this->findAccessibleConversation($id)) {
            return '';
        }
        $archives = CrmArchive::where('conversation_id', $id)->orderBy('id', 'DESC')->get();
        if ($archives->isEmpty()) {
            // Noch keinem Kunden zugeordnet: Platz für den Kundenvorschlag,
            // der Treffer selbst wird per crm_suggest nachgeladen.
            if (CustomerSuggestion::isEnabled() && TokenService::isConnected(auth()->user()->id)) {
                return view('ameise::partials.suggestion', ['conversationId' => (int) $id])->render();
            }

            return '';
        }

        // Die Einträge kommen aus dem lokalen Spiegel — die Seitenleiste
        // braucht dafür keinen Aufruf der Archive-API.
        //
        // Fehlt die Tabelle noch, weil die Migration nach einem Dateiupdate
        // nicht gelaufen ist, zeigt die Seitenleiste einfach keine Einträge,
        // statt ganz auszufallen.
        try {
            $entries = CrmArchiveEntry::where('conversation_id', $id)
                ->orderBy('entry_date')
                ->orderBy('kind')
                ->get()
                ->groupBy(function ($entry) {
                    return (string) $entry->customer_id;
                });
        } catch (\Exception $e) {
            \Helper::log('conversation_archive', 'Archiveinträge konnten nicht gelesen werden: ' . $e->getMessage());
            $entries = collect();
        }

        return view('ameise::partials.contracts', [
            'archives' => $archives,
            'entries' => $entries,
        ])->render();

    }

    private function getCrmUsers($inputs, $result = [])
    {
        $response = [];
        if (!empty($inputs['search_by_mail']) && !empty($inputs['conversation_id'])) {
            // Fremde Konversation: keine Suche über deren Adresse und Inhalt.
            $conversation = $this->findAccessibleConversation($inputs['conversation_id'], ['threads']);
            if ($conversation) {
                $response = $this->findConversationCustomers($conversation);
            }
        }

        if (empty($response)) {
            $search = trim($inputs['search'] ?? '');
            if ($search === '') {
                $result['crmUsers'] = [];
                return response()->json($result);
            }
            $response = $this->apiClient->fetchUserByIdOrName($search);
        }

        if (isset($response['error']) && isset($response['url'])) {
            return response()->json(['error' => 'Redirect', 'url' => $response['url']]);
        }
        $result['crmUsers'] = $this->mapCrmUsers($response);
        return response()->json($result);
    }

    /**
     * Kunden zur Konversation: über die E-Mail-Adresse des Kunden und über
     * Kundennummern in Betreff und Text.
     *
     * @return array Kundendatensätze mit 'reasons', oder die Redirect-Antwort
     *               der API, wenn die Verbindung erneuert werden muss.
     */
    private function findConversationCustomers(Conversation $conversation)
    {
        $groups = [];
        if (!empty($conversation->customer_email)) {
            $response = $this->apiClient->fetchUserByEmail($conversation->customer_email);
            if (isset($response['error']) && isset($response['url'])) {
                return $response;
            }
            $groups[CustomerSuggestion::REASON_EMAIL][] = $response;
        }
        foreach ($this->extractCustomerNumbersFromConversation($conversation) as $customerNumber) {
            $response = $this->apiClient->fetchUserByIdOrName($customerNumber);
            if (isset($response['error']) && isset($response['url'])) {
                return $response;
            }
            $groups[CustomerSuggestion::REASON_NUMBER][] = $response;
        }

        return CustomerSuggestion::merge($groups);
    }

    /**
     * Kundenvorschlag für die Seitenleiste. Ausgeblendet, sobald die
     * Konversation zugeordnet ist oder ihr Absender von der Archivierung
     * ausgeschlossen ist.
     */
    private function suggestCustomers(array $inputs)
    {
        $conversation = $this->findAccessibleConversation($inputs['conversation_id'] ?? null, ['threads']);
        if (!$conversation
            || !CustomerSuggestion::isEnabled()
            || CrmArchive::where('conversation_id', $conversation->id)->exists()
            || $this->archiver->getExcludedSender($conversation) !== null
        ) {
            return response()->json(['hidden' => true]);
        }

        $cacheKey = CustomerSuggestion::cacheKey(auth()->user()->id, $conversation->id);
        $crmUsers = Cache::get($cacheKey);
        if (!is_array($crmUsers)) {
            $response = $this->findConversationCustomers($conversation);
            if (isset($response['error']) && isset($response['url'])) {
                return response()->json(['error' => 'Redirect', 'url' => $response['url']]);
            }
            $crmUsers = $this->mapCrmUsers($response);
            Cache::put($cacheKey, $crmUsers, now()->addMinutes(CustomerSuggestion::CACHE_MINUTES));
        }

        return response()->json(['crmUsers' => $crmUsers]);
    }

    private function mapCrmUsers($response): array
    {
        $crmUsers = [];
        foreach ((array) $response as $data) {
            if (!is_array($data) || !isset($data['Id'])) {
                continue;
            }
            $emails = $phone = [];
            $contactDetails = $this->apiClient->fetchUserDetail($data['Id'], 'kontaktdaten');
            foreach ((array) $contactDetails as $item) {
                if (($item['Typ'] ?? null) === 'email') {
                    $emails[] = $item['Value'];
                } elseif (($item['Typ'] ?? null) === 'telefon') {
                    $phone[] = $item['Value'];
                }
            }
            $crmUsers[] = [
                'id' => $data['Id'],
                'text' => $data['Text'] ?? '',
                'id_name' => ($data['Person']['Vorname'] ?? '') . ' ' . ($data['Person']['Nachname'] ?? '') . '(' . $data['Id'] . ')',
                'first_name' => $data['Person']['Vorname'] ?? '',
                'last_name' => $data['Person']['Nachname'] ?? '',
                'address' => $data['Hauptwohnsitz']['Strasse'] ?? '',
                'zip' => $data['Hauptwohnsitz']['Postleitzahl'] ?? '',
                'city' => $data['Hauptwohnsitz']['Ort'] ?? '',
                'country' => $data['Hauptwohnsitz']['Land'] ?? '',
                'emails' => $emails,
                'phones' => $phone,
                'reasons' => $data['reasons'] ?? [],
            ];
        }

        return $crmUsers;
    }

    private function extractCustomerNumbersFromConversation($conversation)
    {
        $searchableTexts = [];
        if (!empty($conversation->subject)) {
            $searchableTexts[] = $conversation->subject;
        }

        foreach ($conversation->threads as $thread) {
            if (!empty($thread->body)) {
                $searchableTexts[] = $thread->body;
            }
        }

        $customerNumbers = [];

        foreach ($searchableTexts as $text) {
            $numbers = $this->extractCustomerNumbers((string) $text);
            if (!empty($numbers)) {
                $customerNumbers = array_merge($customerNumbers, $numbers);
            }
        }

        return array_values(array_unique($customerNumbers));
    }

    private function extractCustomerNumbers($text)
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

    private function getFSUsers($inputs)
    {
        $response = [];
        $q = $inputs['search'];
        $customers_query = \App\Customer::select(['customers.id', 'first_name', 'last_name', 'emails.email'])->join('emails', 'customers.id', '=', 'emails.customer_id');
        $customers_query->where('emails.email', 'like', '%'.$q.'%');
        $customers_query->orWhere('first_name', 'like', '%'.$q.'%')
            ->orWhere('last_name', 'like', '%'.$q.'%');
        $customers = $customers_query->paginate(20);
        foreach ($customers as $customer) {
            $id = '';
            $text = $customer->getNameAndEmail();
            $id = $customer->email;

            $response['fsUsers'][] = [
                'id'   => $id,
                'text' => $text,
            ];
        }
        return $response;
    }
}

<?php

namespace Modules\AmeiseModule\Services;

use App\Conversation;
use App\Thread;
use Carbon\Carbon;
use Modules\AmeiseModule\Entities\CrmArchive;
use Modules\AmeiseModule\Entities\CrmArchiveThread;

class ConversationArchiver
{
    private const MAX_SUBJECT_LENGTH = 128;

    private $apiClient;

    private $senderExclusion;

    private $recorder;

    private $failures;

    /** Grund des letzten Fehlschlags in archiveConversationWithAttachments(). */
    private $lastAttachmentError;

    /** Alle Anhänge, die seit dem Erzeugen nicht archiviert werden konnten. */
    private $attachmentErrors = [];

    /**
     * Eine Datei liegt beim Senden mehrfach im Speicher: als gelesener Inhalt,
     * im Request-Body von Guzzle und bei Bildern zusätzlich als PDF.
     */
    private const ATTACHMENT_MEMORY_FACTOR = 3;

    public function __construct(
        CrmApiClient $apiClient,
        ?SenderExclusion $senderExclusion = null,
        ?ArchiveEntryRecorder $recorder = null,
        ?ArchiveFailureTracker $failures = null
    ) {
        $this->apiClient = $apiClient;
        $this->senderExclusion = $senderExclusion ?: new SenderExclusion();
        $this->recorder = $recorder ?: new ArchiveEntryRecorder();
        $this->failures = $failures ?: new ArchiveFailureTracker();
    }

    public function getFailureTracker(): ArchiveFailureTracker
    {
        return $this->failures;
    }

    /**
     * Grund, warum der letzte Anhang nicht archiviert werden konnte, oder null.
     */
    public function getLastAttachmentError()
    {
        return $this->lastAttachmentError;
    }

    /**
     * Gründe aller Anhänge, die nicht archiviert werden konnten — auch wenn die
     * Nachricht selbst archiviert wurde und der Thread damit als erledigt gilt.
     *
     * @return string[]
     */
    public function getAttachmentErrors(): array
    {
        return $this->attachmentErrors;
    }

    /**
     * Obergrenze je Anhang in Bytes aus AMEISE_MAX_ATTACHMENT_MB; 0 = keine.
     */
    public static function maxAttachmentBytes(): int
    {
        $megabytes = (float) config('ameisemodule.ameise_max_attachment_mb', 0);

        return $megabytes > 0 ? (int) round($megabytes * 1024 * 1024) : 0;
    }

    /**
     * Grund, warum ein Anhang dieser Größe nicht gesendet wird, oder null.
     *
     * Ohne diese Prüfung bricht ein zu großer Anhang den ganzen PHP-Prozess
     * mit "Allowed memory size exhausted" ab — samt der übrigen Nachrichten
     * des Laufs und ohne verwertbare Meldung.
     */
    public static function attachmentSizeProblem(string $name, int $bytes, ?int $memoryLimit = null, ?int $memoryUsage = null)
    {
        $limit = self::maxAttachmentBytes();
        if ($limit > 0 && $bytes > $limit) {
            return __('Anhang :name (:size MB) überschreitet die eingestellte Grenze von :limit MB.', [
                'name' => $name,
                'size' => self::megabytes($bytes),
                'limit' => self::megabytes($limit),
            ]);
        }

        $memoryLimit = $memoryLimit ?? self::phpMemoryLimit();
        if ($memoryLimit > 0) {
            $available = $memoryLimit - ($memoryUsage ?? memory_get_usage(true));
            if ($bytes * self::ATTACHMENT_MEMORY_FACTOR > $available) {
                return __('Anhang :name (:size MB) ist zu groß für den verfügbaren Arbeitsspeicher (PHP memory_limit).', [
                    'name' => $name,
                    'size' => self::megabytes($bytes),
                ]);
            }
        }

        return null;
    }

    /**
     * memory_limit in Bytes; 0 bei unbegrenzt (-1) oder unlesbarem Wert.
     */
    public static function phpMemoryLimit(?string $value = null): int
    {
        $value = trim((string) ($value ?? ini_get('memory_limit')));
        if ($value === '' || $value === '-1' || !preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $matches)) {
            return 0;
        }

        $bytes = (int) $matches[1];
        switch (strtolower($matches[2])) {
            case 'g':
                $bytes *= 1024;
                // no break
            case 'm':
                $bytes *= 1024;
                // no break
            case 'k':
                $bytes *= 1024;
        }

        return $bytes;
    }

    private static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, ',', '');
    }

    /**
     * Hält fest, welcher Archiveintrag zu welchem Thread bzw. Anhang gehört.
     */
    public function getRecorder(): ArchiveEntryRecorder
    {
        return $this->recorder;
    }

    /**
     * Liefert die in den Einstellungen ausgeschlossene Absenderadresse der
     * Konversation bzw. des Threads oder null.
     */
    public function getExcludedSender($conversation, $thread = null)
    {
        return $this->senderExclusion->getExcludedSender($conversation, $thread);
    }

    /**
     * Benachrichtigt den Benutzer über eine wegen des Absenders übersprungene E-Mail.
     */
    public function notifyExcludedSender($conversation, $sender)
    {
        $this->senderExclusion->notify($conversation, $sender);
    }

    public function shouldArchiveThread($conversation, $thread)
    {
        return self::isArchivableThread($conversation, $thread);
    }

    /**
     * Ob ein Thread überhaupt in die Ameise gehört — ohne Bezug auf eine
     * Verbindung, deshalb auch im Cron nutzbar, bevor ein Job entsteht.
     *
     * @param int|null $firstThreadId ID des ersten Threads der Konversation, falls
     *                                bekannt; sonst wird sie bei Notizen abgefragt.
     */
    public static function isArchivableThread($conversation, $thread, $firstThreadId = null)
    {
        // Never archive system line items (status changes, assignments, etc.).
        // They carry no real content, so the CRM rejects them and the whole
        // archive run would be reported as failed (dialog stays open).
        if ($thread->type == Thread::TYPE_LINEITEM) {
            return false;
        }

        // Skip threads that are not actually sent yet (e.g. auto-saved drafts).
        // Archiving an unsent draft pushes incomplete content to the CRM and may
        // fail, which would otherwise keep the archive dialog from closing.
        if (isset($thread->state) && $thread->state != Thread::STATE_PUBLISHED) {
            return false;
        }

        // FreeScout castet `type` nicht: Unter PHP < 8.1 kommt der Wert als
        // String aus der Datenbank, ein strikter Vergleich ließe dann jede
        // Notiz durch — auch in E-Mail-Konversationen.
        if ((int) $thread->type !== Thread::TYPE_NOTE) {
            return true;
        }

        if ($conversation->type != Conversation::TYPE_PHONE) {
            return false;
        }

        if ($firstThreadId !== null) {
            return (int) $thread->id === (int) $firstThreadId;
        }

        return self::isFirstConversationThread($conversation, $thread);
    }

    private static function isFirstConversationThread($conversation, $thread)
    {
        $firstThreadId = Thread::where('conversation_id', $conversation->id)->orderBy('id', 'asc')->value('id');

        return !is_null($firstThreadId) && (int) $thread->id === (int) $firstThreadId;
    }

    public function createConversationData($conversation, $crm_user_id, $contracts, $divisions, $thread, $user = null)
    {
        $user = $user ?? auth()->user();
        $userTimezone = $user->timezone;
        $x_dio_metadaten = [];
        $metaData = [
            'An' => !empty($thread->to) ? json_decode($thread->to) : null,
            'Von' => !empty($thread->from) ? $thread->from : ($conversation->mailbox_id ? $conversation->mailbox->email : null),
            'CC' =>   !empty($thread->cc) ? json_decode($thread->cc) : null,
            'BCC' =>    !empty($thread->bcc) ? json_decode($thread->bcc) : null,
        ];
        foreach ($metaData as $key => $value) {
            $text = is_array($value) ? implode(', ', $value) : $value;
            $x_dio_metadaten[] = ['Value' => $key, 'Text' => $text];
        }

        $subject = trim((string) ($conversation->subject ?? '')) !== ''
            ? trim((string) $conversation->subject)
            : '(Kein Betreff)';
        if (mb_strlen($subject) > self::MAX_SUBJECT_LENGTH) {
            $x_dio_metadaten[] = ['Value' => 'Vollständiger Betreff', 'Text' => $subject];
        }

        $body = $thread->body ?? '';
        $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5);
        $body = str_replace(['<li>', '</li>'], ["\n- ", ''], $body);
        $body = preg_replace('/<br\s*\/?\s*>/i', "\n", $body);
        $body = preg_replace('/<\/p>\s*<p>/i', "\n\n", $body);
        $body = preg_replace('/<\/div>\s*<div>/i', "\n\n", $body);
        $body = preg_replace('/<\/(p|div)>/i', "\n", $body);
        $body = strip_tags($body);
        $body = preg_replace('/\x{00A0}/u', ' ', $body);
        $body = preg_replace("/\r\n|\r/", "\n", $body);
        $body = preg_replace("/\n{3,}/", "\n\n", $body);
        $body = str_replace("\n", "\r\n", $body);
        
        return [
            'type' =>  ($conversation->type == Conversation::TYPE_EMAIL) ? 'email' : 'telefon',
            'x-dio-metadaten' => $x_dio_metadaten,
            'subject' => $subject,
            'body' => $body,
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Dio-Datum' => Carbon::parse($thread->created_at)->setTimezone($userTimezone)->format('Y-m-d\TH:i:s'),
            'X-Dio-Zuordnungen' => array_merge(
                [['Typ' => 'kunde', 'Id' => $crm_user_id]],
                !is_null($contracts) ? array_map(fn($contract) => ['Typ' => 'vertrag', 'Id' => $contract['id']], $contracts) : [],
                !is_null($divisions) ? array_map(fn($division) => ['Typ' => 'sparte', 'Id' => $division['id']], $divisions) : []
            ),
        ];
    }

    public function archiveConversationWithAttachments($thread, $conversation_data, $user = null, $crmArchiveId = null)
    {
        $allAttachments = $thread->attachments;
        $user = $user ?? auth()->user();
        $userTimezone = $user->timezone;
        $allArchived = true;
        $this->lastAttachmentError = null;
        $conversation = $thread->conversation ?: Conversation::find($thread->conversation_id);

        if ($allAttachments->count() > 0) {
            foreach ($allAttachments as $attachment) {
                $path = storage_path("app/attachment/{$attachment['file_dir']}{$attachment['file_name']}");
                if (!file_exists($path)) {
                    \Helper::log('conversation_archive', 'Attachment file not found: ' . $path);
                    $this->rememberAttachmentError(__('Anhang :name nicht gefunden.', ['name' => $attachment['file_name']]));
                    $allArchived = false;
                    continue;
                }
                $sizeProblem = self::attachmentSizeProblem($attachment['file_name'], (int) @filesize($path));
                if ($sizeProblem !== null) {
                    \Helper::log('conversation_archive', $sizeProblem);
                    $this->rememberAttachmentError($sizeProblem);
                    $allArchived = false;
                    continue;
                }
                $body = file_get_contents($path);
                $mimeType = mime_content_type($path);
                $subject = $attachment['file_name'];
                if (strpos($mimeType, 'image/') === 0 && extension_loaded('imagick')) {
                    try {
                        $img = new \Imagick($path);
                        $img->setImageFormat('pdf');
                        $body = $img->getImagesBlob();
                        $subject = pathinfo($subject, PATHINFO_FILENAME) . '.pdf';
                    } catch (\Exception $e) {
                        \Helper::log('conversation_archive', 'Failed to convert image to PDF: ' . $e->getMessage());
                    }
                }
                $attachmentData = [
                    'type' => 'dokument',
                    'x-dio-metadaten' => $conversation_data['x-dio-metadaten'],
                    'subject' => $subject,
                    'body' => $body,
                    'Content-Type' => 'application/pdf; name="freescout.pdf"',
                    'X-Dio-Zuordnungen' => $conversation_data['X-Dio-Zuordnungen'],
                    'X-Dio-Datum' => Carbon::parse($thread->created_at)->setTimezone($userTimezone)->format('Y-m-d\\TH:i:s')
                ];
                if ($this->apiClient->archiveConversation($attachmentData)) {
                    $this->recorder->recordAttachment(
                        $conversation,
                        $thread,
                        $attachment['id'] ?? null,
                        $attachmentData,
                        $this->apiClient->getLastArchiveEntryId(),
                        $user->id,
                        $userTimezone,
                        $crmArchiveId
                    );
                } else {
                    \Helper::log('conversation_archive', 'Failed to archive attachment: ' . $subject);
                    $this->rememberAttachmentError(__('Anhang :name:', ['name' => $subject]) . ' '
                        . ($this->apiClient->getLastArchiveError() ?: __('Unbekannter Fehler')));
                    $allArchived = false;
                }
            }
        }

        return $allArchived;
    }

    private function rememberAttachmentError(string $error)
    {
        $this->lastAttachmentError = $error;
        $this->attachmentErrors[] = $error;
    }

    public function isScanOnly($conversation)
    {
        return stripos($conversation->subject ?? '', '#scanonly') !== false;
    }

    public function archiveConversationData($conversation, $thread = null, $user = null)
    {
        ConversationLock::run($conversation->id, function () use ($conversation, $thread, $user) {
            $this->archiveConversationDataLocked($conversation, $thread, $user);
        });
    }

    /**
     * Läuft unter der Sperre der Konversation: Die Prüfung, ob ein Thread
     * bereits archiviert ist, und das Setzen des Merkers dürfen nicht von
     * einem zweiten Prozess überholt werden.
     */
    private function archiveConversationDataLocked($conversation, $thread = null, $user = null)
    {
        $thread =  $thread ?? $conversation->getLastThread();
        $user = $user ?? auth()->user();
        if ($this->shouldArchiveThread($conversation, $thread)) {
            // Absender, die in den Einstellungen ausgeschlossen sind, werden
            // nicht archiviert - der Benutzer bekommt eine Mitteilung.
            $excludedSender = $this->getExcludedSender($conversation, $thread);
            if ($excludedSender !== null) {
                $this->notifyExcludedSender($conversation, $excludedSender);

                return;
            }

            $crmArchives = CrmArchive::where('conversation_id', $conversation->id)->get();
            if (count($crmArchives) > 0) {
                foreach ($crmArchives as $crmArchive) {
                    $isArchiveThread = CrmArchiveThread::where('crm_archive_id', $crmArchive->id)->where('thread_id',$thread->id)->first();
                    // Nach einem Fehlschlag erst nach Ablauf der Wartezeit
                    // erneut versuchen; aufgegebene Threads gar nicht mehr.
                    if (!$isArchiveThread && !$this->failures->isDue($thread->id, $crmArchive->id)) {
                        continue;
                    }
                    if(!$isArchiveThread){
                        $contracts = !empty($crmArchive->contracts) ? json_decode($crmArchive->contracts, true) : [];
                        $divisions = !empty($crmArchive->divisions) ? json_decode($crmArchive->divisions, true) : [];
                        $conversation_data = $this->createConversationData($conversation, $crmArchive->crm_user_id, $contracts, $divisions, $thread, $user);
                        $scanOnly = $this->isScanOnly($conversation);
                        $archived = $scanOnly ? true : $this->apiClient->archiveConversation($conversation_data);
                        if ($archived && !$scanOnly) {
                            $this->recorder->recordThread(
                                $conversation,
                                $thread,
                                $conversation_data,
                                $this->apiClient->getLastArchiveEntryId(),
                                $user->id,
                                $user->timezone,
                                $crmArchive->id
                            );
                        }
                        $threadError = $archived ? null : $this->apiClient->getLastArchiveError();
                        $isConnectionError = !$archived && $this->apiClient->lastArchiveErrorIsConnection();
                        $attachmentsArchived = $archived ? $this->archiveConversationWithAttachments($thread, $conversation_data, $user, $crmArchive->id) : false;
                        if($archived && (!$scanOnly || $attachmentsArchived)) {
                            CrmArchiveThread::create(['crm_archive_id' => $crmArchive->id,'thread_id' => $thread->id,'conversation_id'=> $conversation->id ]);
                            $this->failures->clear($thread->id, $crmArchive->id);
                        } else {
                            if ($archived) {
                                $threadError = $this->lastAttachmentError;
                                $isConnectionError = $this->apiClient->lastArchiveErrorIsConnection();
                            }
                            $this->failures->record(
                                $conversation->id,
                                $thread->id,
                                $crmArchive->id,
                                $user->id,
                                $threadError,
                                !$isConnectionError
                            );
                        }
                    }
                }
            } else {
                $response = $this->apiClient->fetchUserByEmail($conversation->customer_email);
                if (count($response) == 1) {
                    $crm_user_id = $response[0]['Id'];
                    $conversation_data  = $this->createConversationData($conversation, $crm_user_id, [], [], $thread, $user);
                    $scanOnly = $this->isScanOnly($conversation);
                    $archived = $scanOnly ? true : $this->apiClient->archiveConversation($conversation_data);
                    if ($archived && !$scanOnly) {
                        $this->recorder->recordThread(
                            $conversation,
                            $thread,
                            $conversation_data,
                            $this->apiClient->getLastArchiveEntryId(),
                            $user->id,
                            $user->timezone
                        );
                    }
                    $attachmentsArchived = $archived ? $this->archiveConversationWithAttachments($thread, $conversation_data, $user) : false;
                    if($archived && (!$scanOnly || $attachmentsArchived)) {
                        $crm_archive = CrmArchive::firstOrNew(['conversation_id' => $conversation->id, 'crm_user_id' => $crm_user_id,'archived_by' => $user->id]);
                        $crm_archive->crm_user = json_encode(['id' => $crm_user_id, 'text' => $response[0]['Text']]);
                        $crm_archive->contracts = null;
                        $crm_archive->divisions = null;
                        $crm_archive->save();
                        // Die Zuordnung entsteht erst hier — die Einträge nachtragen.
                        $this->recorder->linkArchive($conversation->id, $crm_user_id, $crm_archive->id);
                        CrmArchiveThread::create(['crm_archive_id' => $crm_archive->id,'thread_id' => $thread->id,'conversation_id'=> $conversation->id ]);
                    }
                }
            }
        }

    }
}

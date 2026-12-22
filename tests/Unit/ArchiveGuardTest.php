<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use AmeiseTests\Support\TestEnvironment;
use App\Conversation;
use App\User;
use Modules\AmeiseModule\Entities\CrmArchive;
use Modules\AmeiseModule\Http\Middleware\ArchiveGuardMiddleware;
use Modules\AmeiseModule\Services\ArchiveGuard;
use Modules\AmeiseModule\Services\TokenService;

/**
 * Sperre beim Schließen: Konversationen mit Kundenvorschlag erst nach der
 * Archivierung schließen — Spam und Nachrichten ohne Kundenbezug bleiben frei,
 * eine Störung der Ameise sperrt nicht.
 */
class ArchiveGuardTest extends TestCase
{
    /** @var object */
    private $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->store = new class {
            public $values = [];
            public $minutes = [];

            public function get($key)
            {
                return $this->values[$key] ?? null;
            }

            public function put($key, $value, $minutes)
            {
                $this->values[$key] = $value;
                $this->minutes[$key] = $minutes;
            }
        };
    }

    private function guard(?callable $searcher = null): ArchiveGuard
    {
        return new ArchiveGuard($searcher, $this->store);
    }

    private function conversation(array $attributes = []): Conversation
    {
        return Conversation::create($attributes + ['customer_email' => 'kunde@example.com', 'subject' => 'Anfrage']);
    }

    private function ids(array $conversations): array
    {
        return array_map(function ($conversation) {
            return (int) $conversation->id;
        }, $conversations);
    }

    // --- Welche Anfragen schließen ---------------------------------------

    public function testClosingStatusChangeIsDetected(): void
    {
        $this->assertSame([5], ArchiveGuard::closingConversationIds(['action' => 'conversation_change_status', 'status' => '3', 'conversation_id' => '5']));
        $this->assertSame([5, 6], ArchiveGuard::closingConversationIds(['action' => 'bulk_conversation_change_status', 'status' => '3', 'conversation_id' => ['5', '6', '5']]));
        $this->assertSame([5], ArchiveGuard::closingConversationIds(['action' => 'send_reply', 'status' => '3', 'conversation_id' => '5']));
    }

    public function testOtherActionsAndStatusesAreIgnored(): void
    {
        foreach ([
            ['action' => 'conversation_change_status', 'status' => '1', 'conversation_id' => '5'], // aktiv
            ['action' => 'conversation_change_status', 'status' => '4', 'conversation_id' => '5'], // Spam
            ['action' => 'conversation_change_status', 'status' => 'not_spam', 'conversation_id' => '5'],
            ['action' => 'conversation_change_user', 'user_id' => '2', 'conversation_id' => '5'],
            ['action' => 'bulk_conversation_change_user', 'user_id' => '2', 'conversation_id' => ['5']],
            ['action' => 'send_reply', 'status' => '3', 'conversation_id' => ''], // neue Konversation
            ['action' => 'send_reply', 'status' => '2', 'conversation_id' => '5'],
            ['action' => 'send_reply', 'status' => '3', 'conversation_id' => ['5', '6']],
            ['action' => 'conversation_change_status', 'status' => ['3'], 'conversation_id' => '5'],
            ['action' => 'conversation_change_status', 'status' => '3', 'conversation_id' => 'x'],
        ] as $inputs) {
            $this->assertSame([], ArchiveGuard::closingConversationIds($inputs), json_encode($inputs));
        }
    }

    // --- Wann gesperrt wird ----------------------------------------------

    public function testBlocksWhenCustomerWasFoundAndNotArchived(): void
    {
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 2, $this->store);

        $this->assertSame([(int) $conversation->id], $this->ids($this->guard()->blocked([$conversation])));
    }

    public function testNoCustomerFoundDoesNotBlock(): void
    {
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 0, $this->store);

        $this->assertSame([], $this->guard()->blocked([$conversation]));
        $this->assertSame(ArchiveGuard::NO_HITS_MINUTES, $this->store->minutes[ArchiveGuard::hitsKey($conversation->id)]);
    }

    public function testArchivedConversationIsFree(): void
    {
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);
        CrmArchive::create(['conversation_id' => $conversation->id, 'crm_user_id' => '5000000001', 'crm_user' => '{}', 'archived_by' => 1]);

        $this->assertSame([], $this->guard()->blocked([$conversation]));
    }

    public function testAlreadyClosedConversationIsFree(): void
    {
        $conversation = $this->conversation(['status' => ArchiveGuard::STATUS_CLOSED]);
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->assertSame([], $this->guard()->blocked([$conversation]));
    }

    public function testExcludedSenderIsFree(): void
    {
        TestEnvironment::$config['ameisemodule.ameise_excluded_senders'] = '*@example.com';
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->assertSame([], $this->guard()->blocked([$conversation]));
    }

    public function testPreparedArchiveEntryFromWorkflowIsFree(): void
    {
        $conversation = $this->conversation();
        \App\Thread::create(['conversation_id' => $conversation->id, 'type' => \App\Thread::TYPE_NOTE,
            'body' => "Der Kontakthistorieneintrag wurde vorbereitet: <a href='https://www.maklerinfo.biz/maklerportal/?show=kunde&kunde=1&Job_archiveintrag=abc-123'>Zum Historieneintrag</a>"]);
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->assertSame([], $this->guard()->blocked([$conversation->load('threads')]));
    }

    public function testWorkflowNoteWithoutCustomerStillBlocks(): void
    {
        $conversation = $this->conversation();
        \App\Thread::create(['conversation_id' => $conversation->id, 'type' => \App\Thread::TYPE_NOTE,
            'body' => 'Der zugehörige Kunde konnte nicht automatisch ermittelt werden. Bitte ordne diesen selbst zu.']);
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->assertSame([(int) $conversation->id], $this->ids($this->guard()->blocked([$conversation->load('threads')])));
    }

    public function testOverrideLiftsTheBlock(): void
    {
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->guard()->override($conversation, new User(['id' => 4]), 'Kein Kundenbezug');

        $this->assertSame([], $this->guard()->blocked([$conversation]));
        $this->assertSame(ArchiveGuard::OVERRIDE_MINUTES, $this->store->minutes[ArchiveGuard::overrideKey($conversation->id)]);
    }

    // --- Suche, wenn kein Ergebnis bekannt ist -----------------------------

    public function testSearchesWhenNothingIsKnownAndRemembersTheResult(): void
    {
        $conversation = $this->conversation();
        $calls = 0;
        $guard = $this->guard(function () use (&$calls) {
            $calls++;

            return [['Id' => '5000000001']];
        });

        $this->assertCount(1, $guard->blocked([$conversation]));
        $this->assertCount(1, $guard->blocked([$conversation]));
        $this->assertSame(1, $calls, 'zweites Mal aus dem Zwischenspeicher');
        $this->assertSame(ArchiveGuard::HITS_MINUTES, $this->store->minutes[ArchiveGuard::hitsKey($conversation->id)]);
    }

    public function testExpiredConnectionDoesNotBlockAndIsNotRemembered(): void
    {
        $conversation = $this->conversation();
        $guard = $this->guard(function () {
            return ['error' => 'redirect', 'url' => 'https://auth.example/'];
        });

        $this->assertSame([], $guard->blocked([$conversation]));
        $this->assertArrayNotHasKey(ArchiveGuard::hitsKey($conversation->id), $this->store->values);
    }

    public function testFailingSearchDoesNotBlock(): void
    {
        $conversation = $this->conversation();
        $guard = $this->guard(function () {
            throw new \RuntimeException('API nicht erreichbar');
        });

        $this->assertSame([], $guard->blocked([$conversation]));
        $this->assertArrayNotHasKey(ArchiveGuard::hitsKey($conversation->id), $this->store->values);
    }

    public function testLookupsPerRequestAreLimited(): void
    {
        $conversations = [];
        for ($i = 0; $i < ArchiveGuard::MAX_LOOKUPS + 3; $i++) {
            $conversations[] = $this->conversation();
        }
        // Bekannte Treffer zählen nicht gegen die Grenze.
        $known = $this->conversation();
        ArchiveGuard::rememberHits($known->id, 1, $this->store);
        $conversations[] = $known;

        $calls = 0;
        $guard = $this->guard(function () use (&$calls) {
            $calls++;

            return [['Id' => '5000000001']];
        });

        $this->assertCount(ArchiveGuard::MAX_LOOKUPS + 1, $guard->blocked($conversations));
        $this->assertSame(ArchiveGuard::MAX_LOOKUPS, $calls);
    }

    public function testDisabledBySetting(): void
    {
        $this->assertTrue(ArchiveGuard::isEnabled());
        \App\Option::set(ArchiveGuard::OPTION_ENABLED, '0');
        $this->assertFalse(ArchiveGuard::isEnabled());
    }

    // --- Begründung -----------------------------------------------------

    public function testReasonIsValidated(): void
    {
        $this->assertSame('Kein Kunde', ArchiveGuard::normalizeReason("  Kein Kunde \x07 "));
        $this->assertSame("Zeile 1\nZeile 2", ArchiveGuard::normalizeReason("Zeile 1\nZeile 2"));
        $this->assertNull(ArchiveGuard::normalizeReason('ab'));
        $this->assertNull(ArchiveGuard::normalizeReason(str_repeat('x', ArchiveGuard::REASON_MAX_LENGTH + 1)));
        $this->assertNull(ArchiveGuard::normalizeReason(['Liste']));
        $this->assertNull(ArchiveGuard::normalizeReason(null));
    }

    // --- Middleware -------------------------------------------------------

    private function request(array $inputs, string $method = 'POST', string $route = 'conversations.ajax')
    {
        return new class($inputs, $method, $route) {
            private $inputs;
            private $method;
            private $route;

            public function __construct($inputs, $method, $route)
            {
                $this->inputs = $inputs;
                $this->method = $method;
                $this->route = $route;
            }

            public function isMethod($method)
            {
                return strtoupper($method) === $this->method;
            }

            public function route()
            {
                return new class($this->route) {
                    private $name;

                    public function __construct($name)
                    {
                        $this->name = $name;
                    }

                    public function getName()
                    {
                        return $this->name;
                    }
                };
            }

            public function all()
            {
                return $this->inputs;
            }
        };
    }

    private function connectUser(int $id): User
    {
        $user = new User(['id' => $id]);
        TestEnvironment::$user = $user;
        file_put_contents(TokenService::tokenPath($id), json_encode(['access_token' => 'a', 'refresh_token' => 'r']));

        return $user;
    }

    public function testMiddlewareBlocksClosingWithPayloadForFreeScout(): void
    {
        $this->connectUser(4);
        $conversation = $this->conversation(['subject' => 'Schaden melden']);
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $response = (new ArchiveGuardMiddleware())->check(
            $this->request(['action' => 'conversation_change_status', 'status' => '3', 'conversation_id' => (string) $conversation->id]),
            $this->guard()
        );

        $this->assertSame('error', $response->data['status']);
        $this->assertStringContainsString('archivieren', $response->data['msg']);
        $this->assertSame([[
            'id' => (int) $conversation->id,
            'number' => (string) $conversation->id,
            'subject' => 'Schaden melden',
            'url' => '/conversation/' . $conversation->id,
        ]], $response->data['ameise_guard']['conversations']);
    }

    public function testMiddlewareLetsOtherRequestsPass(): void
    {
        $this->connectUser(4);
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);
        $closing = ['action' => 'conversation_change_status', 'status' => '3', 'conversation_id' => (string) $conversation->id];
        $middleware = new ArchiveGuardMiddleware();

        $this->assertNull($middleware->check($this->request($closing, 'GET'), $this->guard()));
        $this->assertNull($middleware->check($this->request($closing, 'POST', 'ameise.ajax'), $this->guard()));
        $this->assertNull($middleware->check($this->request(['action' => 'conversation_change_status', 'status' => '1', 'conversation_id' => (string) $conversation->id]), $this->guard()));

        \App\Option::set(ArchiveGuard::OPTION_ENABLED, '0');
        $this->assertNull($middleware->check($this->request($closing), $this->guard()));
    }

    public function testMiddlewareIgnoresUsersWithoutAmeiseConnection(): void
    {
        TestEnvironment::$user = new User(['id' => 9]);
        $conversation = $this->conversation();
        ArchiveGuard::rememberHits($conversation->id, 1, $this->store);

        $this->assertNull((new ArchiveGuardMiddleware())->check(
            $this->request(['action' => 'conversation_change_status', 'status' => '3', 'conversation_id' => (string) $conversation->id]),
            $this->guard()
        ));
    }

    public function testBulkMessageNamesTheNumberOfBlockedConversations(): void
    {
        $payload = ArchiveGuardMiddleware::payload([$this->conversation(), $this->conversation()], 5);

        $this->assertStringContainsString('2 der gewählten Konversationen', $payload['msg']);
        $this->assertCount(2, $payload['ameise_guard']['conversations']);
    }
}

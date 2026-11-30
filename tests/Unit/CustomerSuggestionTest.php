<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use App\Conversation;
use App\Thread;
use Modules\AmeiseModule\Http\Controllers\AmeiseController;
use Modules\AmeiseModule\Services\CustomerSuggestion;

/**
 * Kundenvorschlag: dieselbe Suche wie im Dialog, jeder Kunde einmal, mit dem
 * Grund des Treffers.
 */
class CustomerSuggestionTest extends TestCase
{
    protected function tearDown(): void
    {
        \App\Option::$values = [];
        parent::tearDown();
    }

    public function testMergeListsEachCustomerOnceWithAllReasons(): void
    {
        $merged = CustomerSuggestion::merge([
            CustomerSuggestion::REASON_EMAIL => [[['Id' => '5000000001', 'Text' => 'Müller, Petra'], ['Id' => '5000000002', 'Text' => 'Müller, Hans']]],
            CustomerSuggestion::REASON_NUMBER => [[['Id' => '5000000002', 'Text' => 'Müller, Hans']], [], null],
        ]);

        $this->assertSame(['5000000001', '5000000002'], array_column($merged, 'Id'));
        $this->assertSame(['email'], $merged[0]['reasons']);
        $this->assertSame(['email', 'number'], $merged[1]['reasons']);
    }

    public function testMergeIgnoresMalformedEntries(): void
    {
        $this->assertSame([], CustomerSuggestion::merge([
            CustomerSuggestion::REASON_EMAIL => [['error' => 'x'], [['Text' => 'ohne Id']], 'kaputt'],
        ]));
    }

    public function testEnabledByDefaultAndSwitchable(): void
    {
        $this->assertTrue(CustomerSuggestion::isEnabled());

        \App\Option::set(CustomerSuggestion::OPTION_ENABLED, '0');
        $this->assertFalse(CustomerSuggestion::isEnabled());

        \App\Option::set(CustomerSuggestion::OPTION_ENABLED, '1');
        $this->assertTrue(CustomerSuggestion::isEnabled());
    }

    public function testCacheKeyPerUserAndConversation(): void
    {
        $this->assertNotSame(CustomerSuggestion::cacheKey(1, 5), CustomerSuggestion::cacheKey(2, 5));
        $this->assertNotSame(CustomerSuggestion::cacheKey(1, 5), CustomerSuggestion::cacheKey(1, 6));
    }

    private function controllerWith($api): AmeiseController
    {
        $controller = (new \ReflectionClass(AmeiseController::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(AmeiseController::class, 'apiClient');
        $property->setAccessible(true);
        $property->setValue($controller, $api);

        return $controller;
    }

    private function find(AmeiseController $controller, Conversation $conversation)
    {
        $method = new \ReflectionMethod(AmeiseController::class, 'findConversationCustomers');
        $method->setAccessible(true);

        return $method->invoke($controller, $conversation);
    }

    private function conversation(?string $email, string $subject, array $bodies = []): Conversation
    {
        $conversation = new Conversation(['customer_email' => $email, 'subject' => $subject]);
        $conversation->setRelation('threads', collect(array_map(function ($body) {
            return new Thread(['body' => $body]);
        }, $bodies)));

        return $conversation;
    }

    public function testSearchesByEmailAndCustomerNumbers(): void
    {
        $api = new class {
            public $calls = [];

            public function fetchUserByEmail($email)
            {
                $this->calls[] = 'mail:' . $email;

                return [['Id' => '5000000001', 'Text' => 'Müller, Petra']];
            }

            public function fetchUserByIdOrName($query)
            {
                $this->calls[] = 'q:' . $query;

                return [['Id' => $query, 'Text' => 'Kunde ' . $query]];
            }
        };

        $result = $this->find($this->controllerWith($api), $this->conversation(
            'petra@example.com',
            'Ihre Anfrage 5000000001',
            ['Siehe auch Kunde 5000000002']
        ));

        $this->assertSame(['mail:petra@example.com', 'q:5000000001', 'q:5000000002'], $api->calls);
        $this->assertSame(['5000000001', '5000000002'], array_column($result, 'Id'));
        $this->assertSame(['email', 'number'], $result[0]['reasons']);
        $this->assertSame(['number'], $result[1]['reasons']);
    }

    public function testStopsAtRedirect(): void
    {
        $api = new class {
            public function fetchUserByEmail($email)
            {
                return ['error' => 'redirect', 'url' => 'https://auth.example/'];
            }

            public function fetchUserByIdOrName($query)
            {
                throw new \LogicException('darf nach dem Redirect nicht mehr suchen');
            }
        };

        $result = $this->find($this->controllerWith($api), $this->conversation('a@example.com', '5000000001'));

        $this->assertSame('https://auth.example/', $result['url']);
    }

    public function testWithoutEmailAndNumberNothingIsQueried(): void
    {
        $api = new class {
            public function fetchUserByEmail($email)
            {
                throw new \LogicException('keine Adresse');
            }

            public function fetchUserByIdOrName($query)
            {
                throw new \LogicException('keine Nummer');
            }
        };

        $this->assertSame([], $this->find($this->controllerWith($api), $this->conversation(null, 'Hallo', ['Text ohne Nummer'])));
    }
}

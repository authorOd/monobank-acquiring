<?php

namespace Vladchornyi\Mono\Tests\Regression;

use PHPUnit\Framework\TestCase;
use Vladchornyi\Mono\Contracts\HttpClientInterface;
use Vladchornyi\Mono\Contracts\PublicKeyCacheInterface;
use Vladchornyi\Mono\Exceptions\MonoApiException;
use Vladchornyi\Mono\Exceptions\MonoJsonException;
use Vladchornyi\Mono\Exceptions\MonoPublicKeyUnavailableException;
use Vladchornyi\Mono\Exceptions\MonoTransportException;
use Vladchornyi\Mono\Http\CurlHttpClient;
use Vladchornyi\Mono\Http\HttpResponse;
use Vladchornyi\Mono\Models\BasketOrderItem;
use Vladchornyi\Mono\Models\DiscountItem;
use Vladchornyi\Mono\Models\InvoiceData;
use Vladchornyi\Mono\Models\MerchantPaymInfoItem;
use Vladchornyi\Mono\Models\SubscriptionData;
use Vladchornyi\Mono\Models\WalletPaymentData;
use Vladchornyi\Mono\MonoClient;
use Vladchornyi\Mono\Services\WebhookService;
use Vladchornyi\Mono\Support\SensitiveData;
use Vladchornyi\Mono\Tests\Support\EcdsaKeys;
use Vladchornyi\Mono\Tests\Support\FakeHttpClient;
use Vladchornyi\Mono\Tests\Support\FaultInjectingPublicKeyCache;
use Vladchornyi\Mono\Webhooks\ArrayPublicKeyCache;
use Vladchornyi\Mono\Webhooks\CachedPublicKeyProvider;
use Vladchornyi\Mono\Webhooks\WebhookPayload;
use Vladchornyi\Mono\Webhooks\WebhookVerifier;

/**
 * One test per defect that was reproduced during the 2.0, 2.1, and 2.2 reviews.
 * Test names describe the defect; each test is the minimal reproduction and must
 * keep failing if the fix regresses.
 */
final class ReproducedDefectsTest extends TestCase
{
    private const BASE = 'https://example.test/api/merchant';
    private const ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    protected function setUp(): void
    {
        foreach (
            [
                [CachedPublicKeyProvider::class, 'processGuards', []],
                [MonoClient::class, 'processLocalCacheWarned', false],
                [ArrayPublicKeyCache::class, 'processShared', null],
            ] as [$class, $property, $value]
        ) {
            $reflection = new \ReflectionProperty($class, $property);
            $reflection->setAccessible(true);
            $reflection->setValue(null, $value);
        }
    }

    public function testSecondClientForTheSameMerchantWithinTheRefreshCooldownWasRateLimited(): void
    {
        $this->requireOpenSsl();
        [$privateKey, $publicKey] = EcdsaKeys::pair();
        $body = '{"invoiceId":"p2_1","status":"success"}';
        $xSign = EcdsaKeys::sign($body, $privateKey);

        $first = new MonoClient('token', self::BASE, new FakeHttpClient(
            new HttpResponse(200, json_encode(['key' => $publicKey], JSON_THROW_ON_ERROR))
        ));
        self::assertTrue(@$first->webhooks()->verify($body, $xSign));

        $second = new MonoClient('token', self::BASE, new FakeHttpClient());
        self::assertTrue($second->webhooks()->verify($body, $xSign));
    }

    public function testCardTokenWalletIdAndEmailLeakedIntoTheApiExceptionMessage(): void
    {
        $calls = [
            'SECRET-TOKEN' => static fn (MonoClient $m) => $m->wallet()->deleteCard('SECRET-TOKEN'),
            'SECRET-WALLET' => static fn (MonoClient $m) => $m->wallet()->getCards('SECRET-WALLET'),
            'secret%40example.com' => static fn (MonoClient $m) => $m->invoices()->getReceipt(
                'p2_1',
                'secret@example.com'
            ),
        ];

        foreach ($calls as $marker => $call) {
            $mono = new MonoClient('token', self::BASE, new FakeHttpClient(new HttpResponse(400, '{}')));

            try {
                $call($mono);
                self::fail('No exception');
            } catch (MonoApiException $exception) {
                self::assertStringNotContainsString($marker, $exception->getMessage());
                self::assertStringNotContainsString($marker, (string) json_encode($exception->getSafeContext()));
                self::assertStringNotContainsString(rawurldecode($marker), $exception->getMessage());
            }
        }
    }

    public function testSparseBasketSerializedAsAJsonObjectAndEmptyMetadataAsAJsonList(): void
    {
        $items = [new BasketOrderItem('a', 1, 100, 'A'), new BasketOrderItem('b', 1, 100, 'B')];
        unset($items[0]);
        $invoice = new InvoiceData(100, merchantPaymInfo: new MerchantPaymInfoItem(basketOrder: $items, metadata: []));

        $json = json_encode($invoice->toArray(), self::ENCODE_FLAGS);

        self::assertStringContainsString('"basketOrder":[{"name":"b"', $json);
        self::assertStringNotContainsString('"basketOrder":{"1"', $json);
        self::assertStringNotContainsString('"metadata":[]', $json);
    }

    public function testAllowMissingModifiedDateFalseDidNotRejectWhenNothingWasStored(): void
    {
        $webhooks = WebhookService::create();

        self::assertFalse($webhooks->shouldApply(['invoiceId' => 'p2_1'], null, false));
    }

    public function testNanosecondTruncationMadeALaterEventLookNotNewer(): void
    {
        $webhooks = WebhookService::create();

        self::assertTrue($webhooks->shouldApply(
            ['invoiceId' => 'p2_1', 'modifiedDate' => '2026-07-01T10:00:00.123456900Z'],
            '2026-07-01T10:00:00.123456100Z'
        ));
        self::assertFalse($webhooks->shouldApply(
            ['invoiceId' => 'p2_1', 'modifiedDate' => '2026-07-01T10:00:00.123456100Z'],
            '2026-07-01T10:00:00.123456900Z'
        ));
    }

    public function testNineDigitFractionsWereRejectedAsInvalidTimestamps(): void
    {
        $event = WebhookPayload::fromArray(['invoiceId' => 'p2_1', 'modifiedDate' => '2026-07-01T10:00:00.123456789Z']);

        self::assertNotNull($event->modifiedDate());
        self::assertSame(123456789, $event->modifiedInstant()?->nanoseconds());
    }

    public function testOutOfRangeTimezoneOffsetsWereNormalisedInsteadOfRejected(): void
    {
        self::assertNull(\Vladchornyi\Mono\Support\Rfc3339::parse('2026-07-01T10:00:00+24:00'));
        self::assertNull(\Vladchornyi\Mono\Support\Rfc3339::parse('2026-07-01T10:00:00+00:99'));
        self::assertNull(\Vladchornyi\Mono\Support\Instant::parse('2026-07-01T10:00:00+00:99'));
        self::assertNotNull(\Vladchornyi\Mono\Support\Rfc3339::parse('2026-07-01T10:00:00-23:59'));
    }

    public function testNamedLegacyConstructorArgumentsWereUnknownParameters(): void
    {
        $mono = new MonoClient('token', self::BASE, new FakeHttpClient());

        $service = @new WebhookService(pubkeyService: $mono->pubkey(), verifier: new WebhookVerifier());

        self::assertInstanceOf(WebhookService::class, $service);
    }

    public function testDiscountTaxWasRestrictedToIntegersAlthoughTheSchemaLeavesItUntyped(): void
    {
        $discount = new DiscountItem(
            DiscountItem::TYPE_DISCOUNT,
            DiscountItem::MODE_VALUE,
            10,
            tax: [8, ['rate' => 20]]
        );

        self::assertSame(
            '{"type":"DISCOUNT","mode":"VALUE","value":10.0,"tax":[8,{"rate":20}]}',
            json_encode($discount->toArray(), self::ENCODE_FLAGS)
        );
    }

    public function testValidityOverThirtyDaysThrewAlthoughMonobankClamps(): void
    {
        self::assertSame(2592000, (new InvoiceData(100, validity: 31 * 86400))->toArray()['validity']);
    }

    public function testFinalizeHoldAllowedAMissingAmountThatTheSchemaRequires(): void
    {
        $reflection = new \ReflectionMethod(\Vladchornyi\Mono\Services\InvoiceService::class, 'finalizeHold');

        self::assertFalse($reflection->getParameters()[1]->isOptional());
        self::assertSame('int', (string) $reflection->getParameters()[1]->getType());
    }

    public function testCancelSubscriptionCalledTheRemoveEndpointThatFailsAfterTheFirstCharge(): void
    {
        $http = new FakeHttpClient(new HttpResponse(200, '{}'));
        (new MonoClient('token', self::BASE, $http))->subscriptions()->cancelSubscription('s1', 100);

        self::assertStringEndsWith('/subscription/edit', $http->requests[0]['url']);
        self::assertSame(100, $http->requests[0]['body']['refundAmount']);
    }

    public function testEventKeyRemovalBrokeOneXHandlers(): void
    {
        self::assertSame('invoice:p2_1', @WebhookPayload::fromArray(['invoiceId' => 'p2_1'])->eventKey());
    }

    public function testGenuineWebhookLookedForgedWhileThePublicKeyWasUnavailable(): void
    {
        $this->requireOpenSsl();
        [$privateKey] = EcdsaKeys::pair();
        $body = '{"invoiceId":"p2_1","status":"success"}';
        $xSign = EcdsaKeys::sign($body, $privateKey);
        $webhooks = (new MonoClient('token', self::BASE, new FakeHttpClient(
            new HttpResponse(503, '{"errCode":"TEMPORARY"}')
        ), publicKeyCache: new ArrayPublicKeyCache()))->webhooks();

        try {
            $webhooks->verify($body, $xSign);
        } catch (MonoApiException $exception) {
            // The first /pubkey call failed; the refresh cooldown is now active.
        }

        $this->expectException(MonoPublicKeyUnavailableException::class);
        $webhooks->verify($body, $xSign);
    }

    public function testMerchantTokenLeakedIntoExceptionTraceArguments(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            new MonoClient('uSECRET-token-value', 'ftp://api.monobank.ua');
            self::fail('An invalid base URL was accepted.');
        } catch (\InvalidArgumentException $exception) {
            $arguments = json_encode(array_column($exception->getTrace(), 'args'), JSON_PARTIAL_OUTPUT_ON_ERROR);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }

        if (PHP_VERSION_ID < 80200) {
            $attributes = (new \ReflectionParameter([MonoClient::class, '__construct'], 'apiKey'))->getAttributes();
            self::assertSame('SensitiveParameter', $attributes[0]->getName());

            return;
        }

        self::assertStringNotContainsString('uSECRET-token-value', (string) $arguments);
    }

    public function testDestroyingAUsedCurlClientCalledTheDeprecatedCurlClose(): void
    {
        if (!extension_loaded('curl')) {
            self::assertFalse(function_exists('curl_init'));
            return;
        }

        $client = new CurlHttpClient(['connect_timeout' => 1, 'timeout' => 1, 'max_retries' => 0]);

        try {
            $client->send('GET', 'http://127.0.0.1:1');   // initializes the reused handle, then fails
        } catch (\Vladchornyi\Mono\Exceptions\MonoTransportException $exception) {
            // Expected: nothing listens on port 1.
        }

        $notices = [];
        set_error_handler(static function (int $level, string $message) use (&$notices): bool {
            $notices[] = $message;

            return true;
        });

        try {
            $client->__destruct();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $notices);
    }

    public function testPlainHttpBaseUrlWouldSendTheTokenInClearText(): void
    {
        $http = new FakeHttpClient();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must use HTTPS');

        try {
            (new MonoClient('token', 'http://api.example.test/api/merchant', $http))->merchant()->getDetails();
        } finally {
            self::assertCount(0, $http->requests);
        }
    }

    public function testSubscriptionListWithoutTheOptionalListFieldBrokeIteration(): void
    {
        $http = new FakeHttpClient(new HttpResponse(200, '{"pagination":{"totalItems":0,"totalPages":0}}'));
        $client = new MonoClient('token', self::BASE, $http);

        self::assertSame(
            [],
            iterator_to_array($client->subscriptions()->iterateSubscriptionList('2026-07-01T10:00:00Z'), false)
        );
    }

    public function testGenuineWebhookWasRejectedWhenTheKeyWasPublishedWhileWaitingForAnotherWorker(): void
    {
        $this->requireOpenSsl();
        [, $oldKey] = EcdsaKeys::pair();
        [$privateKey, $newKey] = EcdsaKeys::pair();
        $record = static fn (string $key, int $fetchedAt): string => json_encode(
            ['version' => 1, 'key' => $key, 'fetchedAt' => $fetchedAt],
            JSON_THROW_ON_ERROR
        );

        // Another worker holds the refresh lock. It publishes the rotated key and
        // releases the lock right after this worker's first read while waiting.
        $current = $record($oldKey, time() - 60);
        $cache = new class ($current, $record($newKey, time())) implements PublicKeyCacheInterface {
            private string $current;
            private string $rotated;
            private bool $waiting = false;
            private bool $released = false;

            public function __construct(string $current, string $rotated)
            {
                $this->current = $current;
                $this->rotated = $rotated;
            }

            public function get(string $key): ?string
            {
                if ($key === 'rotation-race:refresh-lock') {
                    return $this->released ? null : 'another-worker';
                }

                $record = $this->current;

                if ($this->waiting) {
                    $this->current = $this->rotated;
                    $this->released = true;
                }

                return $record;
            }

            public function set(string $key, string $value, int $ttl): void
            {
            }

            public function add(string $key, string $value, int $ttl): bool
            {
                $this->waiting = true;

                return false;
            }

            public function setIfValue(
                string $conditionKey,
                string $expectedValue,
                string $key,
                string $value,
                int $ttl
            ): bool {
                return false;
            }

            public function deleteIfValue(string $key, string $expectedValue): bool
            {
                return false;
            }

            public function delete(string $key): void
            {
            }
        };
        $http = new FakeHttpClient();
        $webhooks = WebhookService::create(new CachedPublicKeyProvider(
            (new MonoClient('token', self::BASE, $http))->pubkey(),
            $cache,
            cacheKey: 'rotation-race'
        ));
        $body = '{"invoiceId":"p2_1","status":"success"}';

        self::assertTrue($webhooks->verify($body, EcdsaKeys::sign($body, $privateKey)));
        self::assertCount(0, $http->requests);
    }

    /**
     * The cached key predates a rotation and the current key cannot be fetched.
     * The old key was returned as "refreshed", so the genuine webhook was
     * reported as forged (400) instead of unverifiable (503).
     *
     * @dataProvider failedForcedRefreshes
     */
    public function testGenuineWebhookWasReportedAsForgedWhenTheRotatedKeyCouldNotBeFetched(
        HttpClientInterface $http,
        FaultInjectingPublicKeyCache $cache
    ): void {
        $this->requireOpenSsl();
        [, $oldKey] = EcdsaKeys::pair();
        [$privateKey] = EcdsaKeys::pair();
        $cache->seed('failed-refresh', $this->keyRecord($oldKey, time() - 60));
        $webhooks = WebhookService::create(new CachedPublicKeyProvider(
            (new MonoClient('token', self::BASE, $http))->pubkey(),
            $cache,
            cacheKey: 'failed-refresh'
        ));
        $body = '{"invoiceId":"p2_1","status":"success"}';

        $this->expectException(MonoPublicKeyUnavailableException::class);
        $webhooks->parseVerified($body, EcdsaKeys::sign($body, $privateKey));
    }

    /**
     * @return array<string, array{HttpClientInterface, FaultInjectingPublicKeyCache}>
     */
    public function failedForcedRefreshes(): array
    {
        $unreachable = new class implements HttpClientInterface {
            public function send(string $method, string $url, array $headers = [], ?array $body = null): HttpResponse
            {
                throw new MonoTransportException('cURL error (28): timed out');
            }
        };
        $outage = new \RuntimeException('cache is down');

        return [
            'network failure' => [$unreachable, new FaultInjectingPublicKeyCache()],
            'API error' => [
                new FakeHttpClient(new HttpResponse(503, '{}')),
                new FaultInjectingPublicKeyCache(),
            ],
            'response without a key' => [
                new FakeHttpClient(new HttpResponse(200, '{}')),
                new FaultInjectingPublicKeyCache(),
            ],
            'shared cache outage' => [
                new FakeHttpClient(),
                (new FaultInjectingPublicKeyCache())->injectFault('add', $outage),
            ],
        ];
    }

    public function testRedeliveryWasReportedAsForgedDuringTheCooldownOfAFailedRefresh(): void
    {
        $this->requireOpenSsl();
        [, $oldKey] = EcdsaKeys::pair();
        [$privateKey, $newKey] = EcdsaKeys::pair();
        $cache = new ArrayPublicKeyCache();
        $cache->set('failed-refresh-cooldown', $this->keyRecord($oldKey, time() - 60), 3600);
        $http = new FakeHttpClient(
            new HttpResponse(503, '{}'),
            new HttpResponse(200, json_encode(['key' => $newKey], JSON_THROW_ON_ERROR))
        );
        $webhooks = WebhookService::create(new CachedPublicKeyProvider(
            (new MonoClient('token', self::BASE, $http))->pubkey(),
            $cache,
            minimumRefreshInterval: 1,
            cacheKey: 'failed-refresh-cooldown'
        ));
        $body = '{"invoiceId":"p2_1","status":"success"}';
        $xSign = EcdsaKeys::sign($body, $privateKey);

        foreach (['/pubkey failed', 'cooldown'] as $delivery) {
            try {
                $webhooks->verify($body, $xSign);
                self::fail("The delivery was judged with an outdated key: {$delivery}.");
            } catch (MonoPublicKeyUnavailableException $exception) {
                self::assertCount(1, $http->requests, $delivery);
            }
        }

        usleep(1100000);
        self::assertTrue($webhooks->verify($body, $xSign));
    }

    public function testGenuineWebhookWasReportedAsForgedWhenAnotherWorkersRefreshFailed(): void
    {
        $this->requireOpenSsl();
        [, $oldKey] = EcdsaKeys::pair();
        [$privateKey] = EcdsaKeys::pair();

        // Another worker holds the lock at add() and releases it without publishing a key.
        $cache = new FaultInjectingPublicKeyCache();
        $cache->seed('other-refresh-failed', $this->keyRecord($oldKey, time() - 60));
        $alwaysLocked = new class ($cache) implements PublicKeyCacheInterface {
            private PublicKeyCacheInterface $cache;

            public function __construct(PublicKeyCacheInterface $cache)
            {
                $this->cache = $cache;
            }

            public function get(string $key): ?string
            {
                return $this->cache->get($key);
            }

            public function set(string $key, string $value, int $ttl): void
            {
                $this->cache->set($key, $value, $ttl);
            }

            public function add(string $key, string $value, int $ttl): bool
            {
                return false;
            }

            public function setIfValue(
                string $conditionKey,
                string $expectedValue,
                string $key,
                string $value,
                int $ttl
            ): bool {
                return $this->cache->setIfValue($conditionKey, $expectedValue, $key, $value, $ttl);
            }

            public function deleteIfValue(string $key, string $expectedValue): bool
            {
                return $this->cache->deleteIfValue($key, $expectedValue);
            }

            public function delete(string $key): void
            {
                $this->cache->delete($key);
            }
        };
        $webhooks = WebhookService::create(new CachedPublicKeyProvider(
            (new MonoClient('token', self::BASE, new FakeHttpClient()))->pubkey(),
            $alwaysLocked,
            cacheKey: 'other-refresh-failed'
        ));
        $body = '{"invoiceId":"p2_1","status":"success"}';

        $this->expectException(MonoPublicKeyUnavailableException::class);
        $webhooks->verify($body, EcdsaKeys::sign($body, $privateKey));
    }

    private function keyRecord(string $key, int $fetchedAt): string
    {
        return json_encode(['version' => 1, 'key' => $key, 'fetchedAt' => $fetchedAt], JSON_THROW_ON_ERROR);
    }

    /**
     * @dataProvider receiptFailures
     * @param HttpResponse|MonoTransportException $failure
     */
    public function testReceiptEmailWasSentAgainOnEveryRetry($failure): void
    {
        $this->requireCurl();
        $http = $this->failingCurlClient($failure);
        $mono = new MonoClient('token', self::BASE, $http);

        try {
            $mono->invoices()->getReceipt('p2_1', 'buyer@example.com');
            self::fail('No exception');
        } catch (MonoApiException | MonoTransportException $exception) {
            self::assertSame(1, $http->attempts, 'every attempt can deliver another e-mail to the buyer');
        }

        $http->attempts = 0;

        try {
            $mono->invoices()->getReceipt('p2_1');
            self::fail('No exception');
        } catch (MonoApiException | MonoTransportException $exception) {
            self::assertSame(3, $http->attempts, 'a receipt request without an e-mail stays retryable');
        }
    }

    /** @return array<string, array{HttpResponse|MonoTransportException}> */
    public function receiptFailures(): array
    {
        return [
            'retryable status' => [new HttpResponse(503, '{}')],
            'transport failure' => [new MonoTransportException('connection reset')],
        ];
    }

    /**
     * @dataProvider dumpFunctions
     * @param callable(mixed): string $dump
     */
    public function testMerchantAndCardTokensWereVisibleInObjectDumps(callable $dump): void
    {
        $mono = new MonoClient('SECRET-MERCHANT', self::BASE, new FakeHttpClient());
        $mono->invoices();
        @$mono->webhooks();

        $payment = new WalletPaymentData('SECRET-CARD', 500, 980, WalletPaymentData::INITIATION_CLIENT);
        $event = WebhookPayload::fromArray([
            'invoiceId' => 'p2_1',
            'walletData' => ['cardToken' => 'SECRET-CARD', 'status' => 'created'],
        ]);

        // Trace arguments are covered by SensitiveParameterTest; PHP < 8.2 cannot hide them.
        $ignoreArguments = ini_set('zend.exception_ignore_args', '1');

        try {
            // A separate client: FakeHttpClient records the raw request headers.
            $failing = new MonoClient('token', self::BASE, new FakeHttpClient(new HttpResponse(400, '{}')));
            $failing->wallet()->deleteCard('SECRET-CARD');
            self::fail('No exception');
        } catch (MonoApiException $exception) {
            self::assertStringContainsString('SECRET-CARD', $exception->getUrl());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArguments);
        }

        $dumps = [
            'client' => $dump($mono),
            'service' => $dump($mono->wallet()),
            'payment' => $dump($payment),
            'webhook payload' => $dump($event),
            'exception' => $dump($exception),
        ];

        foreach ($dumps as $subject => $output) {
            self::assertStringNotContainsString('SECRET', $output, $subject);
            self::assertStringContainsString('[redacted]', rawurldecode($output), $subject);
        }

        self::assertStringContainsString('p2_1', $dumps['webhook payload'], 'other values stay visible');
        self::assertSame('SECRET-CARD', $payment->toArray()['cardToken'], 'only the dump is redacted');
        self::assertSame('SECRET-CARD', $event->get('walletData.cardToken'));
    }

    /** @return array<string, array{callable(mixed): string}> */
    public function dumpFunctions(): array
    {
        return [
            'print_r' => [static fn ($value): string => print_r($value, true)],
            'var_dump' => [static function ($value): string {
                ob_start();
                var_dump($value);

                return (string) ob_get_clean();
            }],
        ];
    }

    /**
     * @dataProvider createdResponsesWithoutAnId
     * @param callable(MonoClient): mixed $call
     */
    public function testCreateCallReturnedASuccessfulResponseWithoutAnId(
        callable $call,
        string $field,
        string $body
    ): void {
        $mono = new MonoClient('token', self::BASE, new FakeHttpClient(new HttpResponse(200, $body)));

        $this->expectException(MonoJsonException::class);
        $this->expectExceptionMessage($field);
        $call($mono);
    }

    /** @return iterable<string, array{callable(MonoClient): mixed, string, string}> */
    public function createdResponsesWithoutAnId(): iterable
    {
        $calls = [
            'createInvoice' => ['invoiceId', static fn (MonoClient $m) => $m->invoices()->createInvoice(
                new InvoiceData(100)
            )],
            'createSubscription' => ['subscriptionId', static fn (MonoClient $m) => $m->subscriptions()
                ->createSubscription(new SubscriptionData(100, 980, null, null, '1m'))],
            'payByToken' => ['invoiceId', static fn (MonoClient $m) => $m->wallet()->payByToken(
                new WalletPaymentData('card-token', 100, 980, WalletPaymentData::INITIATION_MERCHANT)
            )],
        ];

        foreach ($calls as $name => [$field, $call]) {
            yield "{$name}: empty body" => [$call, $field, ''];
            yield "{$name}: empty object" => [$call, $field, '{}'];
            yield "{$name}: blank id" => [$call, $field, '{"' . $field . '":" "}'];
            yield "{$name}: non-string id" => [$call, $field, '{"' . $field . '":null}'];
        }
    }

    public function testNumericMetadataKeysWereRejected(): void
    {
        // PHP turns the array key '123' into the integer 123.
        $info = new MerchantPaymInfoItem(metadata: ['123' => 'order', '-5' => 'shift', 'source' => 'web']);

        self::assertStringContainsString(
            '"metadata":{"123":"order","-5":"shift","source":"web"}',
            (string) json_encode($info->toArray(), self::ENCODE_FLAGS)
        );
    }

    public function testUrlQueryDependedOnTheArgSeparatorIniSetting(): void
    {
        $previous = ini_set('arg_separator.output', '&amp;');

        try {
            $http = new FakeHttpClient(new HttpResponse(200, '{}'));
            (new MonoClient('token', self::BASE, $http))->statements()->getStatement(100, 200);

            self::assertSame(self::BASE . '/statement?from=100&to=200', $http->requests[0]['url']);
            self::assertSame(
                self::BASE . '/statement?from=100&to=200',
                SensitiveData::sanitizeUrl(self::BASE . '/statement?from=100&to=200')
            );
        } finally {
            ini_set('arg_separator.output', (string) $previous);
        }
    }

    public function testSafeUrlLeakedTheEmailWhenTheInputSeparatorWasChanged(): void
    {
        // arg_separator.input can only be set at startup, so the check needs its own process.
        $script = <<<'PHP'
            require $argv[1];
            $url = 'https://example.test/invoice/receipt?invoiceId=p2_1&email=secret%40example.com';
            $exception = new Vladchornyi\Mono\Exceptions\MonoApiException(400, 'GET', $url, '{}');
            echo json_encode([
                'separator' => ini_get('arg_separator.input'),
                'safeUrl' => $exception->getSafeUrl(),
                'context' => $exception->getSafeContext()['safe_url'],
            ]);
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-d', 'arg_separator.input=;', '-r', $script, dirname(__DIR__, 2) . '/vendor/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);

        $safeUrl = 'https://example.test/invoice/receipt?invoiceId=p2_1&email=%5Bredacted%5D';
        self::assertSame(
            ['separator' => ';', 'safeUrl' => $safeUrl, 'context' => $safeUrl],
            json_decode($output, true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param HttpResponse|MonoTransportException $failure
     * @return CurlHttpClient&object{attempts: int}
     */
    private function failingCurlClient($failure): CurlHttpClient
    {
        return new class ($failure) extends CurlHttpClient {
            public int $attempts = 0;

            /** @var HttpResponse|MonoTransportException */
            private $failure;

            /** @param HttpResponse|MonoTransportException $failure */
            public function __construct($failure)
            {
                parent::__construct(['max_retries' => 2, 'retry_delay_ms' => 0, 'max_retry_delay_ms' => 0]);
                $this->failure = $failure;
            }

            /** @param array<string, string> $headers */
            protected function execute(string $method, string $url, array $headers, ?string $json): HttpResponse
            {
                ++$this->attempts;

                if ($this->failure instanceof MonoTransportException) {
                    throw $this->failure;
                }

                return $this->failure;
            }
        };
    }

    private function requireCurl(): void
    {
        if (!extension_loaded('curl')) {
            self::markTestSkipped('cURL is not installed.');
        }
    }

    private function requireOpenSsl(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('OpenSSL is not installed.');
        }
    }
}

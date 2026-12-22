<?php

namespace Vladchornyi\Mono\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Vladchornyi\Mono\Tests\Support\PublicApiSnapshot;

final class PublicApiSnapshotTest extends TestCase
{
    /**
     * 2.1.0 (additive only, reviewed against 2.0.0 `8865f24e…`):
     * MonoPublicKeyUnavailableException, SubscriptionService::iterateSubscriptionList(),
     * SubscriptionService::iterateSubscriptionPayments(), InputValidator::secureBaseUrl().
     *
     * 2.2.0 (additive only, reviewed against 2.1.0 `a1e2174c…`): __debugInfo() on
     * MonoClient, AbstractService, WalletPaymentData, WebhookPayload, MonoApiException.
     */
    private const V2_API_HASH = 'a9b88f03b6781a9ba788a4c632d7f9a24033d0037d7b6a5fae380cf93171bfb7';

    public function testV2PublicApiMatchesTheReviewedSnapshot(): void
    {
        $surface = PublicApiSnapshot::capture(dirname(__DIR__, 2) . '/src');
        $encoded = json_encode(
            $surface,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $actualHash = hash('sha256', $encoded);

        self::assertSame(
            self::V2_API_HASH,
            $actualHash,
            "The public API changed. Review the surface below and update the v2 snapshot intentionally:\n"
                . $encoded
        );
    }
}

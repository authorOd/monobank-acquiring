<?php

namespace Vladchornyi\Mono\Services;

use Vladchornyi\Mono\Exceptions\MonoJsonException;
use Vladchornyi\Mono\Models\WalletPaymentData;
use Vladchornyi\Mono\Support\InputValidator;

/**
 * Tokenized cards (`/api/merchant/wallet`). Requires tokenization to be
 * enabled for the merchant by Monobank support.
 */
class WalletService extends AbstractService
{
    /**
     * Cards saved in a customer wallet.
     *
     * @return array<string, mixed>
     */
    public function getCards(#[\SensitiveParameter] string $walletId): array
    {
        InputValidator::nonEmptyString($walletId, 'walletId');

        return $this->sendRequest('GET', '', null, ['walletId' => $walletId]);
    }

    /**
     * Charge a saved card token (merchant- or client-initiated payment).
     *
     * @return array<string, mixed>
     * @throws MonoJsonException when a 2xx response carries no `invoiceId`
     */
    public function payByToken(WalletPaymentData $paymentData): array
    {
        return $this->requireId(
            $this->sendRequest('POST', '/payment', $paymentData->toArray()),
            'invoiceId',
            'the card may have been charged'
        );
    }

    /**
     * Delete a tokenized card.
     *
     * @return array<string, mixed>
     */
    public function deleteCard(#[\SensitiveParameter] string $cardToken): array
    {
        InputValidator::nonEmptyString($cardToken, 'cardToken');

        return $this->sendRequest('DELETE', '/card', null, ['cardToken' => $cardToken]);
    }
}

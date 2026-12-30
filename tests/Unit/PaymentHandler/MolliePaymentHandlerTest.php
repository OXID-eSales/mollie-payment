<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Mollie\Tests\Unit\PaymentHandler;

use OxidEsales\PaymentBase\Adapter\PaymentContextInterface;
use OxidEsales\PaymentBase\Contract\PaymentContractInterface;
use OxidEsales\PaymentBase\EventSystem\Event\EventContext;
use OxidEsales\PaymentBase\EventSystem\Event\EventInterface;
use OxidEsales\PaymentBase\EventSystem\EventDispatcherInterface;
use OxidEsales\PaymentBase\Service\IframeCheckoutSettingsInterface;
use OxidEsales\Payments\Mollie\Core\MollieDefinitions;
use OxidEsales\Payments\Mollie\EventSystem\Event\MollieCheckoutSessionRequestEvent;
use OxidEsales\Payments\Mollie\PaymentHandler\MolliePaymentHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Core\Exception\OutOfStockException;
use OxidEsales\PaymentBase\Adapter\Exception\ShopOrderException;
use OxidEsales\Payments\Mollie\Service\BasketBuyabilityValidator;
use OxidEsales\Payments\Mollie\Service\BuyabilityFailure;
use OxidEsales\Payments\Mollie\Service\InFlightCheckoutReplayInterface;
use OxidEsales\Payments\Mollie\Service\NotOrderableCheckoutFailure;
use OxidEsales\Payments\Mollie\Service\NotOrderableItemsMessages;

/**
 * MolliePaymentHandler bridges Mollie to one-page-checkout's PaymentHandlerInterface so OPC's
 * PaymentHandlerRegistry can route `oe_payments_mollie` payments (previously "no payment handler
 * found"). It reuses the standard checkout-session event, so these tests drive the
 * dispatch → checkoutUrl → PaymentHandlerResult contract through Registry-free seams.
 */
#[CoversClass(MolliePaymentHandler::class)]
final class MolliePaymentHandlerTest extends TestCase
{
    public function testSupportsOnlyTheMolliePaymentMethod(): void
    {
        $handler = new TestableMolliePaymentHandler($this->dispatcherThatMutates(static fn () => null));

        self::assertTrue($handler->supports(MollieDefinitions::PAYMENT_ID));
        self::assertFalse($handler->supports('oxidcashondel'));
    }

    public function testExposesItsIdentityAndFrontendConfig(): void
    {
        $handler = new TestableMolliePaymentHandler($this->dispatcherThatMutates(static fn () => null));

        self::assertSame('mollie', $handler->getId());
        self::assertSame('Mollie Payment', $handler->getName());
        self::assertSame(
            ['type' => 'mollie', 'renderMode' => 'redirect', 'requiresRedirect' => true],
            $handler->getFrontendConfig(),
        );
    }

    /**
     * IFRAME-03: with the payment-base iframe flag OFF the frontend config is unchanged and no
     * fallback log is emitted (the flag simply does not apply to a redirect-only PSP).
     */
    public function testFrontendConfigStaysRedirectAndIsSilentWhenIframeFlagOff(): void
    {
        $iframe = $this->createMock(IframeCheckoutSettingsInterface::class);
        $iframe->method('isEnabled')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('info');

        $handler = new TestableMolliePaymentHandler(
            $this->dispatcherThatMutates(static fn () => null),
            $logger,
            $iframe,
        );

        self::assertSame(
            ['type' => 'mollie', 'renderMode' => 'redirect', 'requiresRedirect' => true],
            $handler->getFrontendConfig(),
        );
    }

    /**
     * IFRAME-03: with the flag ON, Mollie still advertises redirect (its hosted page forbids
     * framing) and logs the fallback exactly once, no matter how many times the config is read.
     */
    public function testFrontendConfigFallsBackToRedirectAndLogsOnceWhenIframeFlagOn(): void
    {
        $iframe = $this->createMock(IframeCheckoutSettingsInterface::class);
        $iframe->method('isEnabled')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info');

        $handler = new TestableMolliePaymentHandler(
            $this->dispatcherThatMutates(static fn () => null),
            $logger,
            $iframe,
        );

        $config = $handler->getFrontendConfig();
        $handler->getFrontendConfig(); // second read must not log again

        self::assertSame('redirect', $config['renderMode']);
        self::assertTrue($config['requiresRedirect']);
    }

    public function testProcessPaymentReturnsTheMollieCheckoutUrlAsRedirect(): void
    {
        $contract = $this->createMock(PaymentContractInterface::class);
        $contract->method('getId')->willReturn('ct_123');

        $dispatcher = $this->dispatcherThatMutates(static function (EventContext $context) use ($contract): void {
            // Simulate MollieCheckoutSessionHandler: create the payment, stash the checkout URL.
            $context->setContract($contract);
            $context->set('checkoutUrl', 'https://mollie.test/checkout/tr_1');
        });

        $result = (new TestableMolliePaymentHandler($dispatcher))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertTrue($result->isSuccess());
        self::assertSame('ct_123', $result->getContractId());
        self::assertTrue($result->getMetadataValue('requiresRedirect'));
        self::assertSame('https://mollie.test/checkout/tr_1', $result->getMetadataValue('redirectUrl'));
    }

    /**
     * MOL-39 / sprint 145 (AW): another request of this shopper creates the order. This one answers
     * "in progress" - not "Mollie unavailable", and with no redirect.
     */
    public function testProcessPayment_WhenOrderCreationIsAlreadyClaimed_ReturnsTheInProgressResult(): void
    {
        $dispatcher = $this->createMock(\OxidEsales\PaymentBase\EventSystem\EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(
            \OxidEsales\PaymentBase\Checkout\Attempt\OrderCreationAlreadyClaimedException::forContract('ct_123')
        );

        $result = (new TestableMolliePaymentHandler($dispatcher))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertFalse($result->isSuccess());
        self::assertSame(MolliePaymentHandler::ERROR_ORDER_IN_PROGRESS, $result->getErrorCode());
        self::assertSame('MOLLIE_ORDER_IN_PROGRESS', $result->getErrorMessage(), 'the translated sentence of that key');
        self::assertNull($result->getMetadataValue('redirectUrl'));
    }

    public function testProcessPaymentFailsWhenNoCheckoutUrlIsReturned(): void
    {
        $dispatcher = $this->dispatcherThatMutates(static fn (EventContext $context) => null);

        $result = (new TestableMolliePaymentHandler($dispatcher))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertFalse($result->isSuccess());
        self::assertSame('MOLLIE_NO_CHECKOUT_URL', $result->getErrorCode());
    }

    /**
     * MOL-41: the footer and OPC's error bar print the message verbatim, so it is the translated sentence
     * and never carries the contract id (an internal handle of the payment). The id goes to the log.
     */
    public function testNoCheckoutUrlShowsATranslatedSentenceAndLogsTheContractIdInstead(): void
    {
        $contract = $this->createMock(PaymentContractInterface::class);
        $contract->method('getId')->willReturn('ct_123');
        $dispatcher = $this->dispatcherThatMutates(static function (EventContext $context) use ($contract): void {
            $context->setContract($contract);
        });
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('no checkout URL'),
            self::callback(static fn (array $c): bool => ($c['contractId'] ?? null) === 'ct_123'),
        );

        $result = (new TestableMolliePaymentHandler($dispatcher, $logger))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertSame(MolliePaymentHandler::ERROR_NO_CHECKOUT_URL, $result->getErrorCode());
        self::assertSame(
            MolliePaymentHandler::MESSAGE_CHECKOUT_UNAVAILABLE,
            $result->getErrorMessage(),
            'the translated sentence the standard checkout shows in the same case',
        );
        self::assertStringNotContainsString('ct_123', (string) $result->getErrorMessage());
    }

    public function testProcessPaymentSwallowsDispatchFailuresAsAnErrorResult(): void
    {
        // The shared ladder absorbs a failing dispatch into "no checkout available" (same
        // behavior the cl=order flow shows the shopper); MOLLIE_PAYMENT_FAILED remains for
        // failures outside the ladder (e.g. basket preparation).
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new RuntimeException('boom'));

        $result = (new TestableMolliePaymentHandler($dispatcher))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertFalse($result->isSuccess());
        self::assertSame('MOLLIE_NO_CHECKOUT_URL', $result->getErrorCode());
    }

    public function testAFailureOutsideTheLadderShowsTheModulesOwnSentenceAndLogsOnlyTheSummary(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::anything(),
            self::callback(static fn (array $c): bool => $c['exception'] === ['class' => RuntimeException::class, 'code' => 0]
                && !str_contains(json_encode($c) ?: '', 'tkn_fixture')),
        );

        $result = (new TestableMolliePaymentHandler(
            $this->createMock(EventDispatcherInterface::class),
            $logger,
            basketFailure: new RuntimeException('Request body: {"cardToken":"tkn_fixture1"} shopper@example.test'),
        ))->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertSame('MOLLIE_PAYMENT_FAILED', $result->getErrorCode());
        self::assertSame('Mollie payment processing failed.', $result->getErrorMessage());
    }

    // ── Review 2026-10-14 A-H1: the OPC path climbs the SAME ladder as cl=order ────────────────

    /**
     * MOL-15 reached OPC with the shared ladder: address data that went bad since the payment
     * step stops the checkout with the translated sentences — previously this guard existed
     * only in the standard cl=order flow.
     */
    public function testProcessPaymentRefusesBadUserDataBeforeDispatching(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $result = (new TestableMolliePaymentHandler(
            $dispatcher,
            userDataProblems: ['The street field is not valid.', 'The ZIP field is not valid.'],
        ))->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertFalse($result->isSuccess());
        self::assertSame(MolliePaymentHandler::ERROR_USER_DATA_INVALID, $result->getErrorCode());
        self::assertSame(
            'The street field is not valid. The ZIP field is not valid.',
            $result->getErrorMessage(),
        );
    }

    /**
     * MOL-18 reached OPC with the shared ladder: a repeated "Pay" click rejoins the attempt
     * already in flight instead of creating a second contract/payment — previously only the
     * standard cl=order flow had this guard.
     */
    public function testProcessPaymentReplaysAnInFlightAttemptInsteadOfStartingASecondOne(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $replay = $this->createMock(InFlightCheckoutReplayInterface::class);
        $replay->method('checkoutUrl')->willReturn('https://mollie.test/checkout/tr_first');

        $result = (new TestableMolliePaymentHandler($dispatcher, replay: $replay))
            ->processPayment($this->createMock(PaymentContextInterface::class));

        self::assertTrue($result->isSuccess());
        self::assertSame('https://mollie.test/checkout/tr_first', $result->getMetadataValue('redirectUrl'));
        self::assertTrue($result->getMetadataValue('requiresRedirect'));
    }

    /**
     * With the iframe flag ON, Mollie now advertises its OWN OPC footer widget (inline method
     * selector + Components card) so OPC loads it instead of the generic redirect button.
     */
    public function testAdvertisesMollieFooterWidgetWhenIframeFlagOn(): void
    {
        $iframe = $this->createMock(IframeCheckoutSettingsInterface::class);
        $iframe->method('isEnabled')->willReturn(true);

        $handler = new TestableMolliePaymentHandler(
            $this->dispatcherThatMutates(static fn () => null),
            $this->createMock(LoggerInterface::class),
            $iframe,
        );

        self::assertSame('molliecheckoutfooter', $handler->getFrontendConfig()['footerWidget'] ?? null);
    }

    public function testOmitsFooterWidgetWhenIframeFlagOff(): void
    {
        $iframe = $this->createMock(IframeCheckoutSettingsInterface::class);
        $iframe->method('isEnabled')->willReturn(false);

        $handler = new TestableMolliePaymentHandler(
            $this->dispatcherThatMutates(static fn () => null),
            $this->createMock(LoggerInterface::class),
            $iframe,
        );

        self::assertArrayNotHasKey('footerWidget', $handler->getFrontendConfig());
    }

    public function testReadsSelectedMethodAndCardTokenFromContextMetadata(): void
    {
        $context = $this->createMock(PaymentContextInterface::class);
        $context->method('getMetadataValue')->willReturnCallback(
            static fn (string $key): mixed => ['mollieMethod' => 'klarna', 'mollieCardToken' => 'tkn_x'][$key] ?? null
        );

        $handler = new TestableMolliePaymentHandler($this->dispatcherThatMutates(static fn () => null));

        self::assertSame(
            ['selectedMethod' => 'klarna', 'cardToken' => 'tkn_x'],
            $handler->exposeMollieParams($context),
        );
    }

    public function testNormalizesMissingOrEmptyMetadataParamsToNull(): void
    {
        $context = $this->createMock(PaymentContextInterface::class);
        // mollieMethod empty string, mollieCardToken absent (null) → both normalise to null.
        $context->method('getMetadataValue')->willReturnCallback(
            static fn (string $key): mixed => $key === 'mollieMethod' ? '' : null
        );

        $handler = new TestableMolliePaymentHandler($this->dispatcherThatMutates(static fn () => null));

        self::assertSame(['selectedMethod' => null, 'cardToken' => null], $handler->exposeMollieParams($context));
    }

    /**
     * A dispatcher mock whose dispatch() lets the test mutate the checkout EventContext (as the
     * real handler chain would) and returns the event, matching EventDispatcherInterface.
     */
    // ---- MOL-22: an item in the basket is not orderable (OPC footer path) -------------------

    public function testProcessPaymentRefusesANotOrderableItemBeforeDispatchingWithTheShoppersSentences(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $basket = $this->createMock(Basket::class);
        $context = $this->createMock(PaymentContextInterface::class);
        $context->method('getBasket')->willReturn($basket);
        $validator = $this->createMock(BasketBuyabilityValidator::class);
        $validator->method('validate')->with($basket)->willReturn([new BuyabilityFailure('art-1', 'Ocean Eyes')]);

        $result = (new TestableMolliePaymentHandler($dispatcher, null, null, $validator, $this->messages()))
            ->processPayment($context);

        self::assertFalse($result->isSuccess());
        self::assertSame('MOLLIE_ITEMS_NOT_ORDERABLE', $result->getErrorCode());
        self::assertSame('Order cannot be completed. The item "Ocean Eyes" is currently not orderable.', $result->getErrorMessage());
    }

    public function testProcessPaymentTellsTheShopperWhenTheDispatchFailsOnANotOrderableItem(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willThrowException(new ShopOrderException(
            message: 'ERROR_MESSAGE_OUTOFSTOCK_OUTOFSTOCK',
            errorCode: 'article_not_buyable',
            previous: new OutOfStockException('ERROR_MESSAGE_OUTOFSTOCK_OUTOFSTOCK'),
        ));
        $validator = $this->createMock(BasketBuyabilityValidator::class);
        $validator->method('validate')->willReturn([]);
        $context = $this->createMock(PaymentContextInterface::class);
        $context->method('getBasket')->willReturn($this->createMock(Basket::class));

        $result = (new TestableMolliePaymentHandler($dispatcher, null, null, $validator, $this->messages()))
            ->processPayment($context);

        self::assertFalse($result->isSuccess());
        self::assertSame('MOLLIE_ITEMS_NOT_ORDERABLE', $result->getErrorCode());
        self::assertSame('Order cannot be completed.', $result->getErrorMessage());
    }

    private function messages(): NotOrderableItemsMessages
    {
        $messages = $this->createMock(NotOrderableItemsMessages::class);
        $messages->method('messagesFor')->willReturnCallback(static function (NotOrderableCheckoutFailure $failure): array {
            $sentences = ['Order cannot be completed.'];
            foreach ($failure->productTitles() as $title) {
                $sentences[] = sprintf('The item "%s" is currently not orderable.', $title);
            }

            return $sentences;
        });

        return $messages;
    }

    private function dispatcherThatMutates(callable $mutate): EventDispatcherInterface
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (EventInterface $event) use ($mutate): EventInterface {
                if ($event instanceof MollieCheckoutSessionRequestEvent) {
                    $mutate($event->getContext());
                }

                return $event;
            }
        );

        return $dispatcher;
    }
}

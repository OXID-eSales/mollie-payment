<?php

/**
 * Copyright © OXID eSales AG. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace OxidEsales\Payments\Mollie\PaymentHandler;

use OxidEsales\Payments\Mollie\Service\LanguageTranslatorInterface;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\PaymentBase\Adapter\ContractFirstPaymentHandlerInterface;
use OxidEsales\PaymentBase\Adapter\PaymentContextInterface;
use OxidEsales\PaymentBase\Adapter\PaymentHandlerInterface;
use OxidEsales\PaymentBase\Adapter\PaymentHandlerResult;
use OxidEsales\PaymentBase\Logging\ThrowableSummaryInterface;
use OxidEsales\PaymentBase\Service\IframeCheckoutSettingsInterface;
use OxidEsales\Payments\Mollie\Core\MollieDefinitions;
use OxidEsales\Payments\Mollie\Service\CheckoutSessionStarter;
use OxidEsales\Payments\Mollie\Service\CheckoutStartOutcome;
use OxidEsales\Payments\Mollie\Service\CheckoutStartRequest;
use OxidEsales\Payments\Mollie\Service\NotOrderableCheckoutFailure;
use OxidEsales\Payments\Mollie\Service\NotOrderableItemsMessages;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Bridges Mollie to one-page-checkout's `PaymentHandlerInterface`.
 *
 * OPC's `CheckoutService::processCheckout()` looks up a handler by `paymentMethodId` from the
 * `oe.payment.handler`-tagged registry. Without a Mollie handler that lookup fails with
 * "No payment handler found for payment method: oe_payments_mollie" and Mollie cannot be paid
 * through the one-page checkout (it works fine in the standard `cl=order` flow).
 *
 * The handler is a thin wrapper around the SAME checkout-session event the standard flow uses:
 * {@see \OxidEsales\Payments\Mollie\Controller\MollieOrderController::execute()} dispatches
 * {@see MollieCheckoutSessionRequestEvent} and redirects to the `checkoutUrl` the handler chain
 * writes onto the context. Here we build the same context, dispatch the same event, and hand the
 * `checkoutUrl` back to OPC as `metadata.redirectUrl` so its frontend redirects the browser to
 * Mollie's hosted checkout (see one-page-checkout `default_checkout_footer_controller.js`).
 *
 * Mirrors PayPal's `PayPalPaymentHandler` at the OPC boundary — both are redirect PSPs driven by a
 * checkout-session event; neither module inherits from the other.
 */
class MolliePaymentHandler implements ContractFirstPaymentHandlerInterface
{
    /** GRAPH-QL / MS1: the only way a headless client may render Mollie - its hosted page refuses framing. */
    public const UI_MODE_HOSTED = 'hosted';
    /** Inline (iframe) mode: Mollie Components card fields in the client; the token rides in `mollieCardToken`. */
    public const UI_MODE_EMBEDDED = 'embedded';
    /** Error code when a headless client asks for `embedded` / `custom`: nothing is created. */
    public const ERROR_UI_MODE_UNSUPPORTED = 'MOLLIE_UI_MODE_UNSUPPORTED';

    /**
     * Guards the one-time "iframe requested but Mollie cannot be framed" log so it is not emitted
     * on every checkout render (the handler is a DI singleton, so once per process).
     */
    private bool $iframeFallbackLogged = false;

    /** Error code the footer receives when an item in the basket is not orderable (MOL-22). */
    public const ERROR_ITEMS_NOT_ORDERABLE = 'MOLLIE_ITEMS_NOT_ORDERABLE';

    /** Error code the footer receives when the shopper's address data must be fixed first (MOL-15). */
    public const ERROR_USER_DATA_INVALID = 'MOLLIE_USER_DATA_INVALID';

    /** MOL-39: another request of this shopper creates the order; also the language key of the sentence. */
    public const ERROR_ORDER_IN_PROGRESS = 'MOLLIE_ORDER_IN_PROGRESS';

    /** Error code when Mollie gave no checkout URL (e.g. the amount is over the method's limit). */
    public const ERROR_NO_CHECKOUT_URL = 'MOLLIE_NO_CHECKOUT_URL';

    /** MOL-41: the sentence shown for it - the one the standard cl=order flow shows in the same case. */
    public const MESSAGE_CHECKOUT_UNAVAILABLE = 'MOLLIE_CHECKOUT_UNAVAILABLE';

    public function __construct(
        private readonly CheckoutSessionStarter $checkoutStarter,
        private readonly LoggerInterface $logger,
        private readonly IframeCheckoutSettingsInterface $iframeSettings,
        private readonly NotOrderableItemsMessages $notOrderableMessages,
        private readonly ThrowableSummaryInterface $throwableSummary,
        private readonly LanguageTranslatorInterface $translator,
    ) {
    }

    public function getId(): string
    {
        return 'mollie';
    }

    public function getName(): string
    {
        return 'Mollie Payment';
    }

    public function supports(string $paymentMethodId): bool
    {
        return $paymentMethodId === MollieDefinitions::PAYMENT_ID;
    }

    public function processPayment(PaymentContextInterface $context): PaymentHandlerResult
    {
        try {
            if ($this->isHeadless($context)) {
                // GRAPH-QL / MS1: no PHP session on this path. Basket and user come with the
                // PaymentContext (payment-base built them from the persisted user basket), and
                // the ui mode is checked before anything is created.
                $uiMode = $context->getMetadataValue('uiMode') ?? self::UI_MODE_HOSTED;
                if (!in_array($uiMode, [self::UI_MODE_HOSTED, self::UI_MODE_EMBEDDED], true)) {
                    return PaymentHandlerResult::error(
                        sprintf(
                            'Mollie supports uiMode "%s" and "%s" only, "%s" requested',
                            self::UI_MODE_HOSTED,
                            self::UI_MODE_EMBEDDED,
                            (string) $uiMode,
                        ),
                        self::ERROR_UI_MODE_UNSUPPORTED,
                    );
                }
            } else {
                $this->prepareOxidBasket($context);
            }

            // The shared checkout entry ladder (MOL-22 buyability -> MOL-15 user-data gate ->
            // MOL-18 in-flight replay -> dispatch) — the same rungs the standard `cl=order` flow
            // climbs; the order and the whys live in {@see CheckoutSessionStarter}. Until the
            // 2026-10-14 review (A-H1) this path silently lacked the MOL-15 and MOL-18 guards.
            $outcome = $this->checkoutStarter->start($this->buildStartRequest($context));

            return $this->resultFromOutcome($outcome);
        } catch (Throwable $e) {
            $this->logger->error('[MolliePaymentHandler] processPayment failed', [
                'exception' => $this->throwableSummary->fromThrowable($e),
            ]);
            // MOL-22: core refused inside finalizeOrder() because an item is not orderable; the
            // exception's text is a raw translation key - the footer would print it as is.
            $notOrderable = NotOrderableCheckoutFailure::fromThrowable($e);
            if ($notOrderable !== null) {
                return $this->notOrderableResult($notOrderable);
            }

            return PaymentHandlerResult::error('Mollie payment processing failed.', 'MOLLIE_PAYMENT_FAILED');
        }
    }

    /**
     * Translate the shared ladder's outcome into OPC's medium: a PaymentHandlerResult whose
     * metadata carries the redirect (OPC's frontend follows `metadata.redirectUrl`; a replayed
     * in-flight attempt rides the same rails — CheckoutResult defaults a missing contract id).
     */
    private function resultFromOutcome(CheckoutStartOutcome $outcome): PaymentHandlerResult
    {
        if ($outcome->isNotOrderable() && $outcome->notOrderable !== null) {
            return $this->notOrderableResult($outcome->notOrderable);
        }

        if ($outcome->isOrderInProgress()) {
            // MOL-39: the footer prints the message verbatim - a translated sentence.
            return PaymentHandlerResult::error(
                $this->translator->translateString(self::ERROR_ORDER_IN_PROGRESS),
                self::ERROR_ORDER_IN_PROGRESS,
            );
        }

        if ($outcome->hasUserDataProblems()) {
            // The footer prints the error message verbatim — translated sentences, like MOL-22.
            return PaymentHandlerResult::error(
                implode(' ', $outcome->userDataProblems),
                self::ERROR_USER_DATA_INVALID,
            );
        }

        if ($outcome->isRedirect() && $outcome->checkoutUrl !== null) {
            $this->logger->info('[MolliePaymentHandler] Mollie checkout redirect ready', [
                'contractId' => $outcome->contractId,
            ]);

            return PaymentHandlerResult::success(
                contractId: $outcome->contractId,
                clientSecret: null,
                metadata: [
                    'handler' => 'mollie',
                    'requiresRedirect' => true,
                    'redirectUrl' => $outcome->checkoutUrl,
                ],
            );
        }

        // MOL-41: the footer and OPC's error bar print the message verbatim - a translated sentence, never the
        // contract id (an internal handle of the payment). The id is for the log.
        $this->logger->warning('[MolliePaymentHandler] Mollie returned no checkout URL', [
            'contractId' => $outcome->contractId,
        ]);

        return PaymentHandlerResult::error(
            $this->translator->translateString(self::MESSAGE_CHECKOUT_UNAVAILABLE),
            self::ERROR_NO_CHECKOUT_URL,
        );
    }

    /**
     * The footer prints the error message verbatim, so it carries the translated sentences.
     */
    private function notOrderableResult(NotOrderableCheckoutFailure $failure): PaymentHandlerResult
    {
        return PaymentHandlerResult::error(
            implode(' ', $this->notOrderableMessages->messagesFor($failure)),
            self::ERROR_ITEMS_NOT_ORDERABLE,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getFrontendConfig(): array
    {
        // IFRAME-03: Mollie is redirect-only. Even when the payment-base "Use iframe instead of
        // checkout button" flag is ON, Mollie's hosted checkout page sends `X-Frame-Options: DENY`
        // and CSP `frame-ancestors 'self'` (verified 2026-07-29), so browsers refuse to render it
        // in a cross-origin iframe on the shop. We therefore always advertise redirect mode and,
        // when the flag is on, log the fallback once — never emitting an iframe renderMode that
        // would produce a blank/broken embed for the customer.
        $this->logIframeFallbackIfRequested();

        $config = [
            'type' => 'mollie',
            'renderMode' => 'redirect',
            'requiresRedirect' => true,
        ];

        // When the merchant enabled inline checkout, OPC loads Mollie's OWN footer widget (inline
        // method selector + Mollie Components card) instead of the generic redirect button. The
        // payment itself still resolves via a redirect (hosted method page / 3-D Secure), so
        // renderMode stays 'redirect' — only the footer UI changes.
        if ($this->iframeSettings->isEnabled()) {
            $config['footerWidget'] = 'molliecheckoutfooter';
        }

        return $config;
    }

    /**
     * Emit a single informational log when the merchant enabled iframe checkout but Mollie cannot
     * honor it (its hosted page forbids framing). No-op when the flag is off.
     */
    private function logIframeFallbackIfRequested(): void
    {
        if ($this->iframeFallbackLogged || !$this->iframeSettings->isEnabled()) {
            return;
        }

        $this->iframeFallbackLogged = true;
        $this->logger->info(
            '[MolliePaymentHandler] Iframe checkout requested but Mollie\'s hosted page cannot be '
            . 'framed (X-Frame-Options: DENY / frame-ancestors); falling back to redirect.',
        );
    }

    /**
     * Wire the OXID basket to the active user + Mollie payment method so the early-order creation
     * inside the checkout-session event chain (EarlyOrderCreationHandler → finalizeOrder) does not
     * reject with an invalid-delivery/user state. The standard `cl=order` flow gets this from its
     * controller guards; the OPC handler runs before them, so it prepares the basket itself.
     *
     * DOES NOT TOUCH `$_POST['sDeliveryAddressMD5']` — this resolves F10, which was
     * documented and deliberately deferred pending a decision from whoever owns the OPC
     * integration. That decision is now made: the hash is passed THROUGH from the OPC request.
     *
     * What this method used to do, and why it had to stop:
     *
     *     $_POST['sDeliveryAddressMD5'] = $user->getEncodedDeliveryAddress();
     *
     * Two separate faults in one line. First, forging the value server-side made OXID's guard
     * compare a value with itself, so a delivery address that really did change between the
     * address step and finalisation could never be caught — the check was disabled, not
     * satisfied. Second, and the reason it surfaced now, the forged value is INCOMPLETE:
     * `Order::validateDeliveryAddress()` builds `$user->getEncodedDeliveryAddress()` and then
     * APPENDS the selected `oxaddress` row's own encoded form whenever `getDelAddressInfo()`
     * returns one. Measured on the local shop for a guest who had just checked out:
     *
     *     submitted (the old line): 42ce5cac3ff87aa8ec84090e20537a05                                  (32)
     *     expected (core)       : 42ce5cac3ff87aa8ec84090e20537a05477ebb5de0f9ec70d1d5cd251bf5644f  (64)
     *
     * Both required-field sets validated, so the mismatch was the only remaining cause of
     * `finalizeOrder` state 7 (ORDER_STATE_INVALIDDELADDRESSCHANGED). The line was harmless
     * only while no `oxaddress` row existed; OPC-156 began writing one and OPC-217 made one
     * exist in nearly every flow, at which point the short hash was guaranteed to be wrong.
     *
     * OPC already supplies the correct value: `CheckoutService::prepareDeliveryAddressMd5()`
     * computes user-plus-row and injects it immediately before dispatching to this handler
     * (CheckoutService.php:110, handler invoked at :113). Overwriting it was the whole bug.
     *
     * The standard `cl=order` flow is unaffected — there the hash comes from the order form, and
     * this method is only reached on the OPC path.
     *
     * Overridable seam — unit tests stub it to avoid the OXID Registry.
     */
    protected function prepareOxidBasket(PaymentContextInterface $context): void
    {
        $session = Registry::getSession();
        $basket = $session->getBasket();
        if (!$basket instanceof Basket) {
            return;
        }

        $basket->setPayment(MollieDefinitions::PAYMENT_ID);
        $session->setVariable('paymentid', MollieDefinitions::PAYMENT_ID);

        $user = $context->getUser();
        if (!$user instanceof User || !$user->getId()) {
            $user = $session->getUser();
        }
        if ($user instanceof User && $user->getId()) {
            $basket->setBasketUser($user);
        }

        $basket->calculateBasket(true);
    }

    /**
     * Everything the shared ladder needs, read off OPC's agnostic PaymentContext.
     *
     * GRAPH-QL / MS1: a headless context (payment-base HeadlessCheckoutService) carries its own
     * session id (`headless:<basketId>`), the persisted basket's id and the client's return URL;
     * `EarlyOrderCreationHandler` builds the order from `basketId`, `MollieCheckoutSessionHandler`
     * sends the shopper back to `returnUrl`. Nothing is read from the PHP session then.
     *
     * Overridable seam — unit tests stub it to avoid the OXID Registry.
     */
    protected function buildStartRequest(PaymentContextInterface $context): CheckoutStartRequest
    {
        $user = $context->getUser();
        $basket = $context->getBasket();
        $params = $this->mollieParamsFromContext($context);
        $headless = $this->isHeadless($context);
        $basketId = $context->getMetadataValue('basketId');

        return new CheckoutStartRequest(
            user: $user instanceof User ? $user : null,
            basket: $basket instanceof Basket ? $basket : null,
            sessionId: $headless ? (string) $context->getMetadataValue('sessionId') : $this->sessionId(),
            // MollieCheckoutSessionHandler consumes these to pin the chosen method / tokenize a card.
            selectedMethod: $params['selectedMethod'],
            cardToken: $params['cardToken'],
            headless: $headless,
            basketId: $headless && is_string($basketId) ? $basketId : null,
            returnUrl: $headless ? $context->getReturnUrl() : null,
        );
    }

    /**
     * The PHP session id of the Twig / OPC checkout. Overridable seam — never called on the
     * headless path.
     */
    protected function sessionId(): string
    {
        return (string) Registry::getSession()->getId();
    }

    private function isHeadless(PaymentContextInterface $context): bool
    {
        return $context->getMetadataValue('headless') === true;
    }

    /**
     * Read the provider-specific fields carried through OPC's agnostic PaymentContext metadata bag
     * (the Mollie OPC footer widget posts `mollieMethod` / `mollieCardToken`). Pure — no Registry.
     *
     * @return array{selectedMethod: ?string, cardToken: ?string}
     */
    protected function mollieParamsFromContext(PaymentContextInterface $context): array
    {
        return [
            'selectedMethod' => $this->normalizeParam($context->getMetadataValue('mollieMethod')),
            'cardToken' => $this->normalizeParam($context->getMetadataValue('mollieCardToken')),
        ];
    }

    private function normalizeParam(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}

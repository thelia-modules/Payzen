<?php
/*************************************************************************************/
/*                                                                                   */
/*      Thelia	                                                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : info@thelia.net                                                      */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      This program is free software; you can redistribute it and/or modify         */
/*      it under the terms of the GNU General Public License as published by         */
/*      the Free Software Foundation; either version 3 of the License                */
/*                                                                                   */
/*      This program is distributed in the hope that it will be useful,              */
/*      but WITHOUT ANY WARRANTY; without even the implied warranty of               */
/*      MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the                */
/*      GNU General Public License for more details.                                 */
/*                                                                                   */
/*      You should have received a copy of the GNU General Public License            */
/*	    along with this program. If not, see <http://www.gnu.org/licenses/>.         */
/*                                                                                   */
/*************************************************************************************/

namespace Payzen\Controller;

use Exception;
use Payzen\Model\PayzenConfigQuery;
use Payzen\Payzen\PayzenApi;
use Payzen\Payzen\PayzenResponse;
use Payzen\Payzen;
use Payzen\Service\CancelledOrderPaymentAlert;
use Payzen\Service\GatewayOrderId;
use Propel\Runtime\Exception\PropelException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Event\Order\OrderPayTotalEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Order\Exception\OrderStatusTransitionRefusedException;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Module\BasePaymentModuleController;

#[Route('/payzen', name: 'payzen_payment_')]
class PaymentController extends BasePaymentModuleController
{
    /** The module the order was paid with, once the notification found its order: Payzen or PayzenMulti. */
    private ?string $orderModuleCode = null;

    /**
     * The code the confirmation of a payment carries as its source. It has to be the module that holds the primary
     * payment part of the order, which is PayzenMulti for an instalment payment although both come back here: the core
     * accepts the late confirmation of a payment part it released only from that module.
     */
    protected function getModuleCode(): string
    {
        return $this->orderModuleCode ?? "Payzen";
    }

    /**
     * @throws PropelException
     * @throws Exception
     */
    #[Route('/callback', name: 'process', methods: ['POST'])]
    public function processPayzenRequest(Request $request, EventDispatcherInterface $eventDispatcher, CancelledOrderPaymentAlert $cancelledOrderPaymentAlert): Response
    {
        // The response code to the server
        $gateway_response_code = 'ko';

        $payzenResponse = new PayzenResponse(
            $_POST,
            PayzenConfigQuery::read('mode'),
            PayzenConfigQuery::read('test_certificate'),
            PayzenConfigQuery::read('production_certificate')
        );

        $gatewayOrderId = (string) $request->request->get('vads_order_id');
        // Not authenticated yet: nothing but what an order id is made of goes to the log.
        $loggedOrderId = preg_replace('/[^A-Za-z0-9-]/', '?', substr($gatewayOrderId, 0, 32));

        $this->getLog()->addInfo(Translator::getInstance()->trans("Payzen platform request received for order %order.", array('%order' => $loggedOrderId), Payzen::MODULE_DOMAIN));

        if (null !== $order = GatewayOrderId::findOrder($gatewayOrderId)) {
            $order_id = (int) $order->getId();
            $this->orderModuleCode = ModuleQuery::create()->findPk($order->getPaymentModuleId())?->getCode();

            // Check the authenticity of the request
            if ($payzenResponse->isAuthentified()) {
                if (!$this->isPaymentOf($order, $gatewayOrderId, $payzenResponse, $eventDispatcher)) {
                    $this->getLog()->addError(Translator::getInstance()->trans("The payment %transaction received for order %order is not the one of this order: the order is left as it is.", array('%transaction' => (string) $payzenResponse->get('trans_id'), '%order' => $loggedOrderId), Payzen::MODULE_DOMAIN));

                    $gateway_response_code = 'payment_not_of_order';
                } elseif ($payzenResponse->isAcceptedPayment()) {
                    // Payment was accepted.

                    if ($order->isPaid(false)) {
                        // Paid, or further on: an order in preparation or sent never goes back to paid.
                        $this->getLog()->addInfo(Translator::getInstance()->trans("Order ID %id is already paid.", array('%id' => $order_id), Payzen::MODULE_DOMAIN));

                        $gateway_response_code = 'payment_ok_already_done';
                    } elseif ($order->isCancelled()) {
                        // The core lets a cancelled order become paid (a back office may need it), but a cancelled
                        // order has given back its gift cards and its stock: it is left cancelled, and the
                        // merchant is told to refund the payment.
                        $cancelledOrderPaymentAlert->send($order, (string) $payzenResponse->get('trans_id'));

                        $gateway_response_code = 'payment_ok_on_order_cancelled';
                    } else {
                        $this->getLog()->addInfo(Translator::getInstance()->trans("Order ID %id payment was successful.", array('%id' => $order_id), Payzen::MODULE_DOMAIN));

                        try {
                            // Payment OK !
                            $this->confirmPayment($eventDispatcher, $order_id);

                            $gateway_response_code = 'payment_ok';
                        } catch (OrderStatusTransitionRefusedException $exception) {
                            // The core gave the other payment parts of the order back (a gift card) before PayZen
                            // confirmed: it settles the PayZen part again, writes in the order history that the payment
                            // is to be refunded, and leaves the order unpaid. PayZen is told so, instead of an error it
                            // would send the notification again for.
                            $this->getLog()->addError($exception->getMessage());

                            $gateway_response_code = 'payment_ok_on_order_cancelled';
                        }
                    }
                } else if ($payzenResponse->isCancelledPayment()) {
                    // Payment was canceled. An order paid by another attempt stays paid.
                    if (!$order->isPaid(false)) {
                        $this->cancelPayment($eventDispatcher, $order_id);
                    }
                } else {
                    // Payment was not accepted.
                    $this->getLog()->addError(Translator::getInstance()->trans("Order ID %id payment failed.", array('%id' => $order_id), Payzen::MODULE_DOMAIN));

                    if ($order->isPaid()) {
                        $gateway_response_code = 'payment_ko_already_done';
                    } else {
                        $gateway_response_code = 'payment_ko';
                    }
                }
            } else {
                $this->getLog()->addError(Translator::getInstance()->trans("Response could not be authenticated."));

                $gateway_response_code = 'auth_fail';
            }
        } else {
            $this->getLog()->addError(Translator::getInstance()->trans("Unknown order %order.", array('%order' => $loggedOrderId), Payzen::MODULE_DOMAIN));

            $gateway_response_code = 'order_not_found';
        }

        $this->getLog()->info(Translator::getInstance()->trans("Payzen platform request for order %order processing terminated.", array('%order' => $loggedOrderId), Payzen::MODULE_DOMAIN));

        return new Response($payzenResponse->getOutputForGateway($gateway_response_code));
    }

    /**
     * Whether the payment is the one the shop asked for, and not one the merchant created in the PayZen back office with
     * the number of the order, the price of an exchange for one: that one must not pay the order.
     *
     * It carries the transaction the shop opened last for the order or, for an earlier attempt or a payment link sent
     * for the whole order, exactly what the order is to be charged. An id without a transaction on the order is accepted
     * as it always was.
     */
    private function isPaymentOf(Order $order, string $gatewayOrderId, PayzenResponse $payzenResponse, EventDispatcherInterface $eventDispatcher): bool
    {
        $transactionRef = (string) $order->getTransactionRef();

        if ('' === $transactionRef && ctype_digit($gatewayOrderId)) {
            return true;
        }

        if ('' !== $transactionRef && $transactionRef === (string) $payzenResponse->get('trans_id')) {
            return true;
        }

        $currency = (new PayzenApi())->findCurrencyByAlphaCode((string) $order->getCurrency()?->getCode());

        if (null === $currency || (string) $currency->num !== (string) $payzenResponse->get('currency')) {
            return false;
        }

        $toCharge = (new OrderPayTotalEvent($order))->setTax(0)->setIncludePostage(true)->setIncludeDiscount(true);
        $eventDispatcher->dispatch($toCharge, TheliaEvents::ORDER_PAY_GET_TOTAL);

        return $currency->convertAmountToInteger((float) $toCharge->getTotal()) === (int) $payzenResponse->get('amount');
    }
}

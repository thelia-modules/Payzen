<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Payzen\Service;

use Thelia\Model\Order;
use Thelia\Model\OrderQuery;

/**
 * What PayZen knows an order by (vads_order_id): the number its e-mails and its back office show to the merchant and to
 * the buyer, and the one its notification brings back.
 *
 * It is the reference of the order, the number the shop shows everywhere. The id of an order drifts apart from the
 * number of its reference, and is then the number of another order. Digits only are always an id: the one of a payment
 * started before the reference was sent, or of an order whose reference PayZen cannot carry.
 */
final class GatewayOrderId
{
    /** What PayZen accepts, 32 letters, digits and hyphens, less the values that would be read back as an id. */
    private const REFERENCE_PATTERN = '/^(?!\d+$)[A-Za-z0-9-]{1,32}$/D';

    public static function of(Order $order): string
    {
        $reference = (string) $order->getRef();

        return 1 === preg_match(self::REFERENCE_PATTERN, $reference) ? $reference : (string) $order->getId();
    }

    public static function findOrder(string $gatewayOrderId): ?Order
    {
        if (1 === preg_match(self::REFERENCE_PATTERN, $gatewayOrderId)) {
            return OrderQuery::create()->findOneByRef($gatewayOrderId);
        }

        $orderId = filter_var($gatewayOrderId, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return false === $orderId ? null : OrderQuery::create()->findPk($orderId);
    }
}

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

namespace Payzen\Tests;

use Payzen\Model\PayzenConfigQuery;
use Payzen\Payzen;
use Payzen\Payzen\PayzenApi;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\IntegrationTestCase;

/**
 * PayZen shows the merchant and the buyer the reference they read in the shop, not the id of the order: the two
 * numbers drift apart, and the id of an order is then the reference of another one. The notification finds the order
 * by that reference, and still by the id for a payment started before the reference was sent.
 *
 * Boots the shop the module is installed in, on the test database `bin/test-prepare` creates:
 *   vendor/bin/phpunit --bootstrap vendor/autoload.php vendor/thelia/modules/Payzen/Tests
 */
final class OrderReferenceTest extends IntegrationTestCase
{
    private const CERTIFICATE = '1234567890123456';

    /** The transaction the shop opened for the order. */
    private const TRANSACTION = '123456';

    protected function setUp(): void
    {
        parent::setUp();

        PayzenConfigQuery::set('mode', 'TEST');
        PayzenConfigQuery::set('test_certificate', self::CERTIFICATE);
    }

    protected function tearDown(): void
    {
        $_POST = [];

        parent::tearDown();
    }

    #[DataProvider('paymentConfigs')]
    public function testPayzenIsGivenTheReferenceOfTheOrder(string $paymentConfig): void
    {
        self::assertSame('ORD000000900001', $this->sentOrderId($this->order('ORD000000900001'), $paymentConfig));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function paymentConfigs(): iterable
    {
        yield 'single payment' => ['SINGLE'];
        yield 'payment in instalments' => ['MULTI'];
    }

    /**
     * Only digits would be read back as an id, and PayZen accepts 32 letters, digits and hyphens at most.
     */
    #[DataProvider('referencesPayzenCannotCarry')]
    public function testPayzenIsGivenTheIdWhenItCannotCarryTheReference(string $reference): void
    {
        $order = $this->order($reference);

        self::assertSame((string) $order->getId(), $this->sentOrderId($order, 'SINGLE'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function referencesPayzenCannotCarry(): iterable
    {
        yield 'digits only' => ['900002'];
        yield 'a character PayZen refuses' => ['WEB/2026/0001'];
        yield 'too long' => ['ORD-'.str_repeat('9', 29)];
    }

    public function testTheNotificationPaysTheOrderOfTheReferenceNotTheOneWhoseIdIsTheSameNumber(): void
    {
        $sameNumberAsId = $this->order('ORD000000900003');
        $order = $this->order(\sprintf('ORD%012d', $sameNumberAsId->getId()));

        $answer = $this->notify((string) $order->getRef(), '00');

        self::assertStringContainsString('OK-', $answer);
        self::assertTrue($this->reload($order)->isPaid());
        self::assertFalse($this->reload($sameNumberAsId)->isPaid(), 'the payment of another order must not pay this one');
    }

    public function testTheNotificationOfAPaymentStartedWithTheIdStillFindsItsOrder(): void
    {
        $order = $this->order('ORD000000900004');
        $sameNumberAsReference = $this->order(\sprintf('ORD%012d', $order->getId()));

        $answer = $this->notify((string) $order->getId(), '00');

        self::assertStringContainsString('OK-', $answer);
        self::assertTrue($this->reload($order)->isPaid());
        self::assertFalse($this->reload($sameNumberAsReference)->isPaid());
    }

    public function testARefusedPaymentPaysNothing(): void
    {
        $sameNumberAsId = $this->order('ORD000000900005');
        $order = $this->order(\sprintf('ORD%012d', $sameNumberAsId->getId()));

        $answer = $this->notify((string) $order->getRef(), '05');

        self::assertStringContainsString('Paiement invalide traite', $answer);
        self::assertFalse($this->reload($order)->isPaid());
        self::assertFalse($this->reload($sameNumberAsId)->isPaid());
    }

    #[DataProvider('unknownOrderIds')]
    public function testAnUnknownOrderIsReportedToPayzen(string $orderId): void
    {
        self::assertStringContainsString('Impossible de retrouver la commande', $this->notify($orderId, '00'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownOrderIds(): iterable
    {
        yield 'unknown reference' => ['ORD999999999999'];
        yield 'free text typed in the PayZen back office' => ['EXCHANGE-SIZE-M'];
        yield 'nothing' => [''];
        yield 'more digits than an id holds' => [str_repeat('9', 32)];
    }

    public function testAReferenceOf32CharactersIsSentAndFound(): void
    {
        $order = $this->order('ORD-'.str_repeat('8', 28));

        self::assertSame($order->getRef(), $this->sentOrderId($order, 'SINGLE'));
        $this->notify((string) $order->getRef(), '00', ['vads_trans_id' => (string) $this->reload($order)->getTransactionRef()]);
        self::assertTrue($this->reload($order)->isPaid());
    }

    /**
     * The merchant asks for the price of an exchange from the PayZen back office, and types the number of the order.
     */
    #[DataProvider('waysToNameTheOrder')]
    public function testAPaymentCreatedInThePayzenBackOfficeDoesNotPayTheOrder(bool $byId): void
    {
        $order = $this->order('ORD000000900006');

        $answer = $this->notify((string) ($byId ? $order->getId() : $order->getRef()), '00', ['vads_trans_id' => '900001', 'vads_amount' => '1000']);

        self::assertStringContainsString('KO-', $answer);
        self::assertFalse($this->reload($order)->isPaid());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waysToNameTheOrder(): iterable
    {
        yield 'by its reference' => [false];
        yield 'by its id' => [true];
    }

    public function testAnotherTransactionOfTheWholeAmountPaysTheOrder(): void
    {
        $order = $this->order('ORD000000900007');

        $this->notify((string) $order->getRef(), '00', ['vads_trans_id' => '000007']);

        self::assertTrue($this->reload($order)->isPaid());
    }

    public function testTheSameAmountInAnotherCurrencyDoesNotPayTheOrder(): void
    {
        $order = $this->order('ORD000000900008');

        $this->notify((string) $order->getRef(), '00', ['vads_trans_id' => '000008', 'vads_currency' => '756']);

        self::assertFalse($this->reload($order)->isPaid());
    }

    #[DataProvider('laterNotifications')]
    public function testANotificationNeverMovesBackAnOrderAlreadyPaid(string $statusCode, string $result): void
    {
        $order = $this->order('ORD000000900009', $statusCode);

        $this->notify((string) $order->getRef(), $result);

        self::assertSame($statusCode, $this->reload($order)->getOrderStatus()->getCode());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function laterNotifications(): iterable
    {
        // Status codes in full: the models do not exist yet when PHPUnit reads the data sets.
        yield 'in preparation, accepted again' => ['processing', '00'];
        yield 'sent, accepted again' => ['sent', '00'];
        yield 'paid, another attempt abandoned' => ['paid', '17'];
        yield 'sent, another attempt abandoned' => ['sent', '17'];
    }

    public function testANotificationWithAWrongSignatureChangesNothing(): void
    {
        $order = $this->order('ORD000000900010');

        $answer = $this->notify((string) $order->getRef(), '00', certificate: '6543210987654321');

        self::assertStringContainsString('Echec authentification', $answer);
        self::assertFalse($this->reload($order)->isPaid());
    }

    private function order(string $reference, string $statusCode = OrderStatus::CODE_NOT_PAID): Order
    {
        $fixtures = $this->createFixtureFactory();
        $customer = $fixtures->customer($fixtures->customerTitle());
        $fixtures->address($customer, overrides: ['label' => 'Home'])->setIsDefault(1)->save();
        $order = $fixtures->order($customer, ['statusCode' => $statusCode, 'paymentModuleCode' => 'Payzen']);
        $fixtures->orderProduct($order, ['price' => '100.000000', 'promoPrice' => '100.000000']);
        $order->setRef($reference)->setTransactionRef(self::TRANSACTION)->save();

        return $order;
    }

    private function reload(Order $order): Order
    {
        $reloaded = OrderQuery::create()->findPk($order->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function sentOrderId(Order $order, string $paymentConfig): string
    {
        $module = static::getContainer()->get('module.Payzen');
        self::assertInstanceOf(Payzen::class, $module);

        $field = (new \ReflectionMethod($module, 'getPayzenParameters'))->invoke($module, $order, $paymentConfig, '')['vads_order_id'];
        self::assertTrue($field->isValid(), 'the field must accept what the module sends');

        return (string) $field->getValue();
    }

    /**
     * The notification PayZen posts to the shop, signed with the test certificate.
     *
     * @param array<string, string> $overrides
     */
    private function notify(string $orderId, string $result, array $overrides = [], string $certificate = self::CERTIFICATE): string
    {
        $fields = array_merge([
            'vads_order_id' => $orderId,
            'vads_result' => $result,
            'vads_trans_id' => self::TRANSACTION,
            'vads_amount' => '10000',
            'vads_currency' => '978',
            'vads_ctx_mode' => 'TEST',
        ], $overrides);
        $fields['signature'] = (new PayzenApi())->sign($fields, $certificate);
        // The controller reads the notification from $_POST, as the PayZen library does.
        $_POST = $fields;

        $response = static::$kernel->handle(Request::create('/payzen/callback', 'POST', $fields), HttpKernelInterface::SUB_REQUEST, false);

        return (string) $response->getContent();
    }
}

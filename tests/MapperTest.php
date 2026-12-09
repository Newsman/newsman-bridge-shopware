<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Tests;

use Newsman\Bridge\Shopware\Mapper\OrderMapper;
use Newsman\Bridge\Shopware\Mapper\SubscriberMapper;
use Newsman\Sdk\Exception\InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * The mappers against Shopware's own entities, filled the way the data layer fills them.
 */
final class MapperTest extends TestCase
{
    /**
     * @param array<string, mixed> $payload
     */
    private static function line(string $id, string $type, ?string $productId, int $quantity, float $unitPrice, array $payload = [], ?string $parentId = null): OrderLineItemEntity
    {
        $line = new OrderLineItemEntity();
        $line->setId($id);
        $line->setUniqueIdentifier($id);
        $line->setType($type);
        $line->setProductId($productId);
        $line->setQuantity($quantity);
        $line->setUnitPrice($unitPrice);
        $line->setTotalPrice($unitPrice * $quantity);
        $line->setPayload($payload);
        if (null !== $parentId) {
            $line->setParentId($parentId);
        }

        return $line;
    }

    private static function order(): OrderEntity
    {
        $customer = new OrderCustomerEntity();
        $customer->setEmail('john@x.ro');
        $customer->setFirstName('John');
        $customer->setLastName('Doe');
        $address = new OrderAddressEntity();
        $address->setPhoneNumber('0723123456');
        $currency = new CurrencyEntity();
        $currency->setIsoCode('EUR');
        $state = new StateMachineStateEntity();
        $state->setTechnicalName('in_progress');

        $order = new OrderEntity();
        $order->setId('0193a0b0c0d0e0f0a0b0c0d0e0f0a0b0');
        $order->setOrderNumber('10042');
        $order->setOrderCustomer($customer);
        $order->setBillingAddress($address);
        $order->setCurrency($currency);
        $order->setStateMachineState($state);
        $order->setShippingTotal(15.0);
        $order->setShippingCosts(new CalculatedPrice(15.0, 15.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $order->setAmountTotal(99.97);
        $order->setOrderDateTime(new \DateTimeImmutable('2026-12-06 12:30:00', new \DateTimeZone('UTC')));
        $order->setLineItems(new OrderLineItemCollection([
            self::line('l1', 'product', 'aaaa1111', 3, 24.99, ['productNumber' => 'SW-23']),
            self::line('l2', 'product', 'bbbb2222', 1, 20.0, ['productNumber' => 'SW-40']),
            self::line('l3', 'product', 'cccc3333', 1, 0.0, ['productNumber' => 'SW-41'], 'l2'),
            self::line('l4', 'promotion', null, 1, -10.0, ['code' => 'WELCOME']),
        ]));

        return $order;
    }

    public function testAnOrderIsCopiedWithItsProductsAndAmounts(): void
    {
        self::assertSame([
            'order_no' => '10042',
            'email' => 'john@x.ro',
            'firstname' => 'John',
            'lastname' => 'Doe',
            'phone' => '0723123456',
            'created_at' => '2026-12-06 12:30:00',
            'status' => 'in_progress',
            'discount' => 10.0,
            'discount_code' => 'WELCOME',
            'shipping' => 15.0,
            'fees' => 0,
            'total' => 99.97,
            'currency' => 'EUR',
            'products' => [
                ['id' => 'aaaa1111', 'quantity' => 3, 'price' => 24.99, 'variation_code' => ''],
                ['id' => 'bbbb2222', 'quantity' => 1, 'price' => 20.0, 'variation_code' => ''],
            ],
        ], (new OrderMapper())->toOrder(self::order())->toArray());
    }

    public function testTheProductNumberCanBeSentAsTheProductId(): void
    {
        $products = (new OrderMapper(true))->toOrder(self::order())->toProducts();

        self::assertSame(['SW-23', 'SW-40'], array_column($products, 'id'));
    }

    public function testAnOrderKeptBeforeTaxSendsItsUnitPricesWithTax(): void
    {
        $order = self::order();
        $order->setTaxStatus('net');
        $line = $order->getLineItems()?->get('l1');
        self::assertNotNull($line);
        // 3 x 24.99 before tax, 14.24 of tax on the line.
        $line->setPrice(new CalculatedPrice(24.99, 74.97, new CalculatedTaxCollection([new CalculatedTax(14.24, 19.0, 74.97)]), new TaxRuleCollection()));

        // The promotion: 10.00 before tax, 1.90 of tax; shipping: 15.00 before tax, 2.85 of tax.
        $promotion = $order->getLineItems()?->get('l4');
        self::assertNotNull($promotion);
        $promotion->setPrice(new CalculatedPrice(-10.0, -10.0, new CalculatedTaxCollection([new CalculatedTax(-1.9, 19.0, -10.0)]), new TaxRuleCollection()));
        $order->setShippingCosts(new CalculatedPrice(15.0, 15.0, new CalculatedTaxCollection([new CalculatedTax(2.85, 19.0, 15.0)]), new TaxRuleCollection()));

        $mapped = (new OrderMapper())->toOrder($order);
        $products = $mapped->toProducts();

        self::assertSame(29.74, $products[0]['price']);
        // A line without tax details keeps its price.
        self::assertSame(20.0, $products[1]['price']);
        // The discount and the shipping get their tax too, like the prices.
        self::assertSame(11.9, $mapped->toDetails()['discount']);
        self::assertSame(17.85, $mapped->toDetails()['shipping']);
    }

    public function testAnOrderLoadedWithoutItsPartsIsRefusedWithTheWayToLoadIt(): void
    {
        $order = new OrderEntity();
        $order->setId('0193a0b0c0d0e0f0a0b0c0d0e0f0a0b0');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('OrderMapper::criteria()');
        (new OrderMapper())->toOrder($order);
    }

    public function testTheCriteriaAskForEveryPartTheMapperReads(): void
    {
        $criteria = OrderMapper::criteria(['0193a0b0c0d0e0f0a0b0c0d0e0f0a0b0']);

        self::assertSame(['0193a0b0c0d0e0f0a0b0c0d0e0f0a0b0'], $criteria->getIds());
        foreach (OrderMapper::ASSOCIATIONS as $association) {
            self::assertTrue($criteria->hasAssociation($association), $association);
        }
    }

    public function testACustomerAndTheBuyerOfAnOrderAsSubscribers(): void
    {
        $mapper = new SubscriberMapper();
        $customer = new CustomerEntity();
        $customer->setEmail(' ana@x.ro ');
        $customer->setFirstName('Ana');
        $customer->setLastName('Pop');

        self::assertSame(['email' => 'ana@x.ro', 'firstname' => 'Ana', 'lastname' => 'Pop'], $mapper->toSubscriber($customer));
        self::assertSame(['email' => 'john@x.ro', 'firstname' => 'John', 'lastname' => 'Doe'], $mapper->toSubscriber(self::order()));
    }
}

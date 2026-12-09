<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Mapper;

use Newsman\Sdk\Exception\InvalidArgumentException;
use Newsman\Sdk\Remarketing\Order;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

/**
 * Turns a Shopware order into the order object of the SDK:
 *
 *     $entity = $this->orderRepository->search(OrderMapper::criteria([$orderId]), $context)->first();
 *     $order = (new OrderMapper())->toOrder($entity);
 *     (new OrderSync($client))->saveOrder($listId, $order);
 *
 * What is copied: the order number, the email and names of the order customer, the phone of
 * the billing address, one product per product line (product id, quantity, unit price with
 * tax), shipping, the promotions as the discount with their codes, the total with the
 * currency of the order, the state and the date (Shopware keeps it in UTC).
 *
 * Shopware loads the parts of an order only when asked: load the order with criteria(), or
 * add the same associations to your own criteria.
 */
final class OrderMapper
{
    /** What the mapper reads besides the order itself. */
    public const ASSOCIATIONS = ['orderCustomer', 'billingAddress', 'lineItems', 'currency', 'stateMachineState'];

    private bool $useProductNumber;

    /**
     * @param bool $useProductNumber Send the product number (the SKU the shop shows) as the product id,
     *                               in place of Shopware's own id. Use what your product feed uses.
     */
    public function __construct(bool $useProductNumber = false)
    {
        $this->useProductNumber = $useProductNumber;
    }

    /**
     * Criteria that load an order with everything the mapper reads.
     *
     * @param array<int, string>|null $orderIds The orders to load; null for criteria to add your own filters to
     */
    public static function criteria(?array $orderIds = null): Criteria
    {
        $criteria = new Criteria($orderIds);
        foreach (self::ASSOCIATIONS as $association) {
            $criteria->addAssociation($association);
        }

        return $criteria;
    }

    /**
     * @throws InvalidArgumentException When a part of the order was not loaded
     */
    public function toOrder(OrderEntity $order): Order
    {
        $customer = $order->getOrderCustomer();
        $lineItems = $order->getLineItems();
        $currency = $order->getCurrency();
        if (null === $customer || null === $lineItems || null === $currency) {
            throw new InvalidArgumentException('The Shopware order was loaded without its customer, line items or currency: load it with OrderMapper::criteria().');
        }

        // An order of a business customer keeps its amounts before tax, while its total has the
        // tax in: the tax is added to every amount sent, so they are all in the same terms.
        $net = 'net' === $order->getTaxStatus();

        $mapped = Order::create((string) ($order->getOrderNumber() ?? $order->getId()))
            ->customer(
                $customer->getEmail(),
                $customer->getFirstName(),
                $customer->getLastName(),
                (string) ($order->getBillingAddress()?->getPhoneNumber() ?? '')
            )
            ->shipping(round($order->getShippingTotal() + ($net ? $order->getShippingCosts()->getCalculatedTaxes()->getAmount() : 0.0), 2))
            ->total(round($order->getAmountTotal(), 2), $currency->getIsoCode())
            ->createdAt($order->getOrderDateTime());

        $state = $order->getStateMachineState()?->getTechnicalName();
        if (null !== $state && '' !== $state) {
            $mapped->status($state);
        }

        $discount = 0.0;
        $codes = [];
        foreach ($lineItems as $line) {
            $type = (string) $line->getType();
            if ('promotion' === $type) {
                $discount += abs($line->getTotalPrice() + ($net ? self::tax($line) : 0.0));
                $code = trim((string) ($line->getPayloadValue('code') ?? ''));
                if ('' !== $code) {
                    $codes[] = $code;
                }

                continue;
            }
            // Product lines only, and not the parts of a line (a product inside a bundle).
            if ('product' !== $type || null !== $line->getParentId() || $line->getQuantity() <= 0) {
                continue;
            }
            $id = $this->useProductNumber
                ? (string) ($line->getPayloadValue('productNumber') ?? '')
                : (string) ($line->getProductId() ?? $line->getReferencedId() ?? '');
            if ('' === $id) {
                continue;
            }
            $unitPrice = $line->getUnitPrice();
            if ($net) {
                $unitPrice += self::tax($line) / $line->getQuantity();
            }
            $mapped->addProduct($id, $line->getQuantity(), round($unitPrice, 2));
        }
        if ($discount > 0 || [] !== $codes) {
            $mapped->discount(round($discount, 2), [] === $codes ? null : implode(',', array_unique($codes)));
        }

        return $mapped;
    }

    /**
     * The tax of an order line (negative on a promotion line).
     */
    private static function tax(OrderLineItemEntity $line): float
    {
        return (float) ($line->getPrice()?->getCalculatedTaxes()->getAmount() ?? 0.0);
    }
}

<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Mapper;

use Newsman\Sdk\Exception\InvalidArgumentException;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\OrderEntity;

/**
 * Turns a person of the shop into the subscriber the SDK sends: the array
 * Helper\SubscriberImporter takes, also the values of subscriber.saveSubscribe.
 *
 *     $rows[] = (new SubscriberMapper())->toSubscriber($customer);   // CustomerEntity
 *     $rows[] = (new SubscriberMapper())->toSubscriber($order);      // the buyer of an order, also a guest
 *
 * Only the email and the names are copied. Add properties yourself.
 */
final class SubscriberMapper
{
    /**
     * @return array{email: string, firstname: string, lastname: string}
     *
     * @throws InvalidArgumentException When an order was loaded without its customer, or there is no email
     */
    public function toSubscriber(CustomerEntity|OrderCustomerEntity|OrderEntity $source): array
    {
        if ($source instanceof OrderEntity) {
            $source = $source->getOrderCustomer()
                ?? throw new InvalidArgumentException('The Shopware order was loaded without its customer: add the "orderCustomer" association.');
        }

        $email = trim($source->getEmail());
        if ('' === $email) {
            throw new InvalidArgumentException('The person has no email address.');
        }

        return ['email' => $email, 'firstname' => trim($source->getFirstName()), 'lastname' => trim($source->getLastName())];
    }
}

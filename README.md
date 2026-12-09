# NewsMAN PHP SDK in Shopware 6

For authors of Shopware plugins that call NewsMAN (Shopware 6.7). Two things:

1. `Newsman\Bridge\Shopware\ClientProvider`: the API client of a sales channel, built from the
   configuration of your plugin. Each sales channel can have its own NewsMAN account.
2. `Newsman\Bridge\Shopware\NewsmanShopwareBundle`: Shopware's own mail (order confirmations,
   password resets, flows) sent through the NewsMAN transactional API, with a `newsman+api://`
   mailer DSN.

```sh
composer require newsman/newsman-bridge-shopware
```

## The client, per sales channel

Two fields in the `Resources/config/config.xml` of your plugin:

```xml
<input-field>
    <name>newsmanUserId</name>
    <label>NewsMAN user id</label>
</input-field>
<input-field type="password">
    <name>newsmanApiKey</name>
    <label>NewsMAN API key</label>
</input-field>
```

## Dependency injection

Return the bundle of this package from your plugin class (it also brings the mailer transport,
see below):

```php
use Newsman\Bridge\Shopware\NewsmanShopwareBundle;
use Shopware\Core\Framework\Parameter\AdditionalBundleParameters;

public function getAdditionalBundles(AdditionalBundleParameters $parameters): array
{
    return [new NewsmanShopwareBundle()];
}
```

The bundle defines `newsman.shopware.client_provider`, a parent service with the configuration
service of the shop, its logger and (when one is defined) a transport already wired. The
provider of your plugin adds two arguments, in `Resources/config/services.xml`:

```xml
<services>
    <defaults autowire="true">
        <!-- A class of this file that asks for Newsman\Sdk\ClientProviderInterface gets this plugin's provider. -->
        <bind key="Newsman\Sdk\ClientProviderInterface" type="service" id="my_plugin.newsman"/>
    </defaults>

    <service id="my_plugin.newsman" parent="newsman.shopware.client_provider">
        <argument key="$configDomain">MyPlugin.config</argument>      <!-- the configuration domain of your plugin -->
        <argument key="$userAgentSuffix">my-plugin/1.2.0</argument>
    </service>

    <service id="MyPlugin\Subscriber\NewsletterSubscriber">
        <tag name="kernel.event_subscriber"/>
    </service>
</services>
```

```php
use Newsman\Sdk\ClientProviderInterface;
use Newsman\Sdk\Exception\NewsmanException;

public function __construct(private readonly ClientProviderInterface $newsman) {}

try {
    $this->newsman->get($context->getSalesChannelId())
        ->subscriber()->saveSubscribe($listId, $email, $firstName, $lastName, $ip, null);
} catch (NewsmanException $exception) {
    // Never let a NewsMAN outage, or a sales channel that is not configured, break the checkout.
}
```

- `get($salesChannelId)` gives the client of that sales channel. A sales channel without values
  of its own inherits the ones saved for "All sales channels". `get()` reads those directly.
- `isConfigured($salesChannelId)` tells whether both values are there, without a call to
  NewsMAN.
- Other field names: the arguments `$userIdField` and `$apiKeyField`.
- **Name the service after your plugin** and bind the interface inside your file (`bind`).
  Service ids are shared by every plugin of the shop: a service or an alias with the id
  `Newsman\Sdk\ClientProviderInterface` would be replaced by the next plugin that does the same.
- A binding that no service of the file uses is an error when the container is built: add it
  together with the first class that asks for the interface.
- Without the bundle, define the provider in full:

  ```xml
  <service id="my_plugin.newsman" class="Newsman\Bridge\Shopware\ClientProvider">
      <argument type="service" id="Shopware\Core\System\SystemConfig\SystemConfigService"/>
      <argument>MyPlugin.config</argument>
      <argument>my-plugin/1.2.0</argument>
      <argument type="service" id="logger"/>        <!-- optional: failed calls in the shop's log -->
  </service>
  ```

## The shop's mail through NewsMAN

With the bundle switched on in the plugin class (see "Dependency injection"), in the
`.env.local` of the shop:

```dotenv
MAILER_DSN=newsman+api://USER_ID:API_KEY@default?list_id=1000
```

and in the administration, Settings > Mailer, choose "Use environment's configuration" as the
preferred email agent (a new shop is in that state). The DSN options are those of
`newsman/newsman-bridge-symfony-mailer` (`list_id` is required, `account_id` picks an SMTP account).

- When the package is required in the shop's own `composer.json`, Symfony Flex adds the bundle
  to `config/bundles.php` by itself, and the DSN works without a plugin. Both at once is fine:
  Shopware loads the bundle once.
- When the bundle is loaded only by your plugin and the plugin is deactivated, the shop no
  longer knows the DSN and cannot send mail: change `MAILER_DSN` before deactivating it.

Tested with Shopware 6.7.16 (PHP 8.4), with a plugin that uses this package as shown here:
the provider injected by interface, the client per sales channel, failed calls in the shop's
log, and Shopware's mailer through NewsMAN, with the bundle loaded by a plugin and by
`config/bundles.php`.

In a project that uses Symfony Flex (the Shopware production template does), `composer
require` adds the bundle to `config/bundles.php` by itself. That is fine: Shopware skips a
plugin's additional bundle that is already registered.

## Good to know

- **Bulk work** (customer, newsletter recipient and order export): run it from a scheduled task
  or a message handler with `Helper\SubscriberImporter` and `Helper\OrderSync`, not inside a
  storefront request.
- **Another HTTP transport**: define a service with the id `Newsman\Sdk\Http\TransportInterface`
  and the mailer transport and every provider built on the parent service use it.
- **Shopware version**: the package requires `shopware/core` `~6.7.0` and PHP 8.2.

## Orders and customers for NewsMAN

Two small classes copy Shopware's own entities into what the SDK sends, so a plugin does not
write that code again.

```php
use Newsman\Bridge\Shopware\Mapper\OrderMapper;
use Newsman\Bridge\Shopware\Mapper\SubscriberMapper;
use Newsman\Sdk\Helper\OrderSync;

// Shopware loads the parts of an order only when asked: these criteria ask for them.
$entity = $this->orderRepository->search(OrderMapper::criteria([$orderId]), $context)->first();

$order = (new OrderMapper())->toOrder($entity);                 // Newsman\Sdk\Remarketing\Order
(new OrderSync($this->newsman->get($entity->getSalesChannelId())))->saveOrder($listId, $order);

$row = (new SubscriberMapper())->toSubscriber($customer);       // CustomerEntity, or an order (its buyer)
// ['email' => ..., 'firstname' => ..., 'lastname' => ...]
```

- The order: the order number, the email and names of the order customer, the phone of the
  billing address, one product per product line (the product id, the quantity, the unit
  price with tax), shipping, the promotion lines as the discount with their codes, the total,
  the currency of the order, the state (`open`, `in_progress`, `completed`, `cancelled`), the
  date as Shopware keeps it (UTC).
- An order of a business customer keeps its amounts before tax while its total has the tax
  in; the mapper adds the tax to the prices, the discount and the shipping, so everything
  sent is in the same terms as the total.
- The product id is Shopware's own id. `new OrderMapper(true)` sends the product number (the
  SKU the shop shows) in its place: use what your product feed uses.
- `OrderMapper::criteria()` without ids gives criteria to add your own filters to; an order
  loaded without its parts is refused with a message that says so.
- The result is the SDK's order object: change it before it is sent when your shop needs
  something else (`$order->status('paid')`).
- The subscriber: the email and the names only. Add properties yourself.

Tested with Shopware 6.7.16, including an order with a promotion code.

## Working on this package

```sh
composer update
composer check        # the coding standard, then the tests
composer cs:fix       # applies the coding standard
```

Until the packages are published, `composer.json` takes `newsman/newsman-sdk-php` and the other NewsMAN packages this one needs
from their Git repositories (`repositories`, type `vcs`); these entries go away once the
packages are on Packagist.

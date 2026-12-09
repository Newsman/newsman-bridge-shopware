<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware;

use Newsman\Bridge\SymfonyMailer\NewsmanTransportFactory;
use Newsman\Sdk\Http\TransportInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Two things for a Shopware plugin:
 *
 * - Teaches the mailer of the shop the "newsman+api://" DSN, so Shopware's mail (order
 *   confirmations, password resets, flows) goes out through the NewsMAN transactional API.
 * - Defines "newsman.shopware.client_provider", a parent for the client provider service of
 *   the plugin: the plugin adds its configuration domain and its name, the rest is wired.
 *
 * A plugin switches it on by returning it from getAdditionalBundles():
 *
 *     public function getAdditionalBundles(AdditionalBundleParameters $parameters): array
 *     {
 *         return [new \Newsman\Bridge\Shopware\NewsmanShopwareBundle()];
 *     }
 */
final class NewsmanShopwareBundle extends AbstractBundle
{
    /** The id of the parent service a plugin builds its client provider on. */
    public const CLIENT_PROVIDER_PARENT = 'newsman.shopware.client_provider';

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->services()->set(NewsmanTransportFactory::class)
            ->args([
                new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                null,
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            // Define a service with the id Newsman\Sdk\Http\TransportInterface to send the calls another way.
            ->call('setSdkTransport', [new Reference(TransportInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)])
            ->tag('mailer.transport_factory');

        // <service id="my_plugin.newsman" parent="newsman.shopware.client_provider"> with the
        // arguments $configDomain and $userAgentSuffix. Abstract: it is never built by itself.
        $container->services()->set(self::CLIENT_PROVIDER_PARENT, ClientProvider::class)
            ->abstract()
            ->arg('$systemConfig', new Reference(SystemConfigService::class))
            ->arg('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
            ->arg('$transport', new Reference(TransportInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
    }
}

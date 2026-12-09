<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Tests;

use Newsman\Bridge\Shopware\NewsmanShopwareBundle;
use Newsman\Sdk\Http\TransportInterface;
use Newsman\Sdk\Testing\MockTransport;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A Symfony kernel with the framework bundle and the bridge's bundle: the mailer of Shopware is
 * the Symfony one, built by the same "mailer.transport_factory" service.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct()
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new NewsmanShopwareBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/newsman-shopware-tests/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/newsman-shopware-tests/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'mailer' => ['dsn' => 'newsman+api://7:abc@default?list_id=1000'],
        ]);
        $container->services()->set(TransportInterface::class, MockTransport::class)->public();
        // The mailer services are private; the tests reach them through public aliases.
        $container->services()->alias('test.mailer', 'mailer.mailer')->public();

        // What a shop has, and the services.xml of a plugin as the README gives it.
        $container->services()->set(SystemConfigService::class, StaticSystemConfigService::class)->args([[
            'MyPlugin.config.newsmanUserId' => '7',
            'MyPlugin.config.newsmanApiKey' => 'abc',
        ]]);
        $container->import(__DIR__ . '/Fixtures/services.xml');
    }
}

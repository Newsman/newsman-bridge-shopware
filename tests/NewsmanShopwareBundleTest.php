<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Tests;

use Newsman\Bridge\Shopware\ClientProvider;
use Newsman\Bridge\Shopware\NewsmanShopwareBundle;
use Newsman\Sdk\Http\TransportInterface;
use Newsman\Sdk\Testing\MockTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final class NewsmanShopwareBundleTest extends TestCase
{
    private TestKernel $kernel;

    protected function setUp(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/newsman-shopware-tests');
        $this->kernel = new TestKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove(sys_get_temp_dir() . '/newsman-shopware-tests');
    }

    public function testAPluginBuildsItsProviderOnTheParentService(): void
    {
        $container = $this->kernel->getContainer();

        $provider = $container->get('my_plugin.newsman');
        self::assertInstanceOf(ClientProvider::class, $provider);
        self::assertSame('7-abc', $provider->get()->getConfig()->getToken());
        self::assertStringContainsString('my-plugin/1.2.0', $provider->get()->getConfig()->getUserAgent());

        // The calls go through the transport service of the shop when there is one.
        $http = $container->get(TransportInterface::class);
        self::assertInstanceOf(MockTransport::class, $http);
        $http->queueResult([]);
        $provider->get()->list()->all();
        self::assertSame('Bearer 7-abc', $http->getLastRequest()?->getHeader('Authorization'));
    }

    public function testAClassOfThePluginThatAsksForTheInterfaceGetsThatProvider(): void
    {
        $container = $this->kernel->getContainer();

        $consumer = $container->get(PluginService::class);
        self::assertInstanceOf(PluginService::class, $consumer);
        self::assertSame($container->get('my_plugin.newsman'), $consumer->newsman);
    }

    public function testTheParentItselfIsNotAService(): void
    {
        self::assertFalse($this->kernel->getContainer()->has(NewsmanShopwareBundle::CLIENT_PROVIDER_PARENT));
    }

    public function testTheMailerSendsThroughNewsmanWithTheNewsmanDsn(): void
    {
        $container = $this->kernel->getContainer();
        $transport = $container->get(TransportInterface::class);
        self::assertInstanceOf(MockTransport::class, $transport);
        $transport->queueResult([['send_id' => 'abc123', 'status' => 'queued', 'email' => 'jane@example.org']]);

        $mailer = $container->get('test.mailer');
        self::assertInstanceOf(MailerInterface::class, $mailer);
        $mailer->send((new Email())->from('shop@example.org')->to('jane@example.org')->subject('Your order')->text('Thank you.'));

        $request = $transport->getLastRequest();
        self::assertNotNull($request);
        self::assertStringEndsWith('/transactional/messageSendRaw', $request->getUrl());
        self::assertSame('Bearer 7-abc', $request->getHeaders()['Authorization']);
        $params = $transport->getLastParams();
        self::assertSame(['jane@example.org'], $params['recipients'] ?? null);
    }
}

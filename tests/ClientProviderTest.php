<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Tests;

use Newsman\Bridge\Shopware\ClientProvider;
use Newsman\Sdk\Exception\ApiException;
use Newsman\Sdk\Exception\InvalidArgumentException;
use Newsman\Sdk\Exception\NewsmanException;
use Newsman\Sdk\Testing\MockTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;

final class ClientProviderTest extends TestCase
{
    private const CHANNEL = '98432def39fc4624b33213a56b8c944d';

    /**
     * @param array<string, mixed> $config
     */
    private function provider(array $config, ?MockTransport $transport = null, ?AbstractLogger $logger = null): ClientProvider
    {
        return new ClientProvider(new StaticSystemConfigService($config), 'MyPlugin.config', 'my-plugin/1.2.0', $logger, $transport);
    }

    public function testTheClientUsesTheValuesSavedForAllSalesChannels(): void
    {
        $transport = new MockTransport();
        $transport->queueResult([['list_id' => '1000', 'list_name' => 'Shop', 'list_type' => 'newsletter']]);

        $provider = $this->provider(['MyPlugin.config.newsmanUserId' => ' 7 ', 'MyPlugin.config.newsmanApiKey' => "abc\n"], $transport);
        $lists = $provider->get()->list()->all();

        self::assertSame('Shop', $lists[0]['list_name']);
        $request = $transport->getLastRequest();
        self::assertNotNull($request);
        self::assertSame('Bearer 7-abc', $request->getHeaders()['Authorization']);
        self::assertStringContainsString('my-plugin/1.2.0', $request->getHeaders()['User-Agent']);
    }

    public function testASalesChannelWithItsOwnAccountGetsItsOwnClient(): void
    {
        $provider = $this->provider([
            'MyPlugin.config.newsmanUserId' => '7',
            'MyPlugin.config.newsmanApiKey' => 'abc',
            self::CHANNEL => ['MyPlugin.config.newsmanUserId' => '9', 'MyPlugin.config.newsmanApiKey' => 'xyz'],
        ]);

        self::assertSame('9-xyz', $provider->get(self::CHANNEL)->getConfig()->getToken());
        self::assertSame('7-abc', $provider->get()->getConfig()->getToken());
        // A sales channel without values of its own shares the client of "all sales channels".
        self::assertSame($provider->get(), $provider->get('0f1e2d3c4b5a69788796a5b4c3d2e1f0'));
    }

    public function testTheFieldNamesCanBeChanged(): void
    {
        $provider = new ClientProvider(
            new StaticSystemConfigService(['MyPlugin.config.user' => 7, 'MyPlugin.config.key' => 'abc']),
            'MyPlugin.config',
            'my-plugin/1.2.0',
            null,
            null,
            'user',
            'key'
        );

        self::assertSame('7-abc', $provider->get()->getConfig()->getToken());
    }

    public function testWithoutCredentialsNewsmanIsNotConfigured(): void
    {
        $provider = $this->provider(['MyPlugin.config.newsmanUserId' => '7', 'MyPlugin.config.newsmanApiKey' => null]);

        self::assertFalse($provider->isConfigured());
        self::assertFalse($provider->isConfigured(self::CHANNEL));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('NewsMAN is not configured for this sales channel.');
        $provider->get();
    }

    public function testOneCatchCoversMalformedCredentialsAndApiErrors(): void
    {
        $provider = $this->provider(['MyPlugin.config.newsmanUserId' => 'seven', 'MyPlugin.config.newsmanApiKey' => 'abc']);
        self::assertTrue($provider->isConfigured());

        $this->expectException(NewsmanException::class);
        $provider->get();
    }

    public function testTheCallsGoToTheLoggerOfTheShop(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };
        $transport = new MockTransport();
        $transport->queueError(132, 'Invalid list');

        try {
            $this->provider(['MyPlugin.config.newsmanUserId' => '7', 'MyPlugin.config.newsmanApiKey' => 'abc'], $transport, $logger)->get()->segment()->all(1000);
            self::fail('The API error was expected.');
        } catch (ApiException) {
            self::assertSame('warning', $logger->records[0][0]);
            self::assertStringContainsString('NewsMAN API call {operation} failed', $logger->records[0][1]);
        }
    }
}

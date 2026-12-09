<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware;

use Newsman\Sdk\Client;
use Newsman\Sdk\ClientProviderInterface;
use Newsman\Sdk\Config;
use Newsman\Sdk\Exception\InvalidArgumentException;
use Newsman\Sdk\Http\TransportInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Gives the NewsMAN API client of a sales channel, built from the configuration of a Shopware
 * plugin (its Resources/config/config.xml).
 *
 *     $lists = $provider->get($context->getSalesChannelId())->list()->all();
 *
 * A sales channel without values of its own inherits the ones saved for all sales channels, as
 * every plugin configuration does.
 */
final class ClientProvider implements ClientProviderInterface
{
    /** @var array<string, Client> */
    private array $clients = [];

    /**
     * @param string $configDomain    The configuration domain of your plugin, for example "MyPlugin.config"
     * @param string $userAgentSuffix Names your plugin in the calls, for example "my-plugin/1.2.0"
     * @param string $userIdField     The name of the config.xml field that holds the NewsMAN user id
     * @param string $apiKeyField     The name of the config.xml field that holds the NewsMAN API key
     */
    public function __construct(
        private readonly SystemConfigService $systemConfig,
        private readonly string $configDomain,
        private readonly string $userAgentSuffix = 'shopware',
        private readonly ?LoggerInterface $logger = null,
        private readonly ?TransportInterface $transport = null,
        private readonly string $userIdField = 'newsmanUserId',
        private readonly string $apiKeyField = 'newsmanApiKey',
    ) {}

    /**
     * Whether the sales channel has both the user id and the API key.
     *
     * @param string|null $salesChannelId Null for the values saved for all sales channels
     */
    public function isConfigured($salesChannelId = null): bool
    {
        $salesChannelId = self::salesChannelId($salesChannelId);

        return '' !== $this->value($this->userIdField, $salesChannelId) && '' !== $this->value($this->apiKeyField, $salesChannelId);
    }

    /**
     * @param string|null $salesChannelId Null for the values saved for all sales channels
     *
     * @throws InvalidArgumentException When the sales channel has no NewsMAN credentials, or they are
     *                                  malformed. It is a NewsmanException, so one catch covers it
     *                                  and the API errors.
     */
    public function get($salesChannelId = null): Client
    {
        $salesChannelId = self::salesChannelId($salesChannelId);
        $userId = $this->value($this->userIdField, $salesChannelId);
        $apiKey = $this->value($this->apiKeyField, $salesChannelId);
        if ('' === $userId || '' === $apiKey) {
            throw new InvalidArgumentException('NewsMAN is not configured for this sales channel.');
        }

        // Sales channels that share an account share a client.
        $cacheKey = hash('sha256', $userId . '-' . $apiKey);

        return $this->clients[$cacheKey] ??= new Client(
            Config::fromCredentials($userId, $apiKey)->withUserAgentSuffix($this->userAgentSuffix),
            $this->transport,
            $this->logger
        );
    }

    private static function salesChannelId(mixed $salesChannelId): ?string
    {
        if (null === $salesChannelId || is_string($salesChannelId)) {
            return $salesChannelId;
        }

        throw new InvalidArgumentException('The sales channel must be given as its id (a string), or null for the values saved for all sales channels.');
    }

    private function value(string $field, ?string $salesChannelId): string
    {
        $value = $this->systemConfig->get($this->configDomain . '.' . $field, $salesChannelId);

        return is_scalar($value) ? trim((string) $value) : '';
    }
}

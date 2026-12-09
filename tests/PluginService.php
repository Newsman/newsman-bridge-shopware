<?php

declare(strict_types=1);

namespace Newsman\Bridge\Shopware\Tests;

use Newsman\Sdk\ClientProviderInterface;

/**
 * A class of a plugin: it asks for the interface and gets the provider of the plugin.
 */
final class PluginService
{
    public function __construct(public readonly ClientProviderInterface $newsman) {}
}

<?php

declare(strict_types=1);

namespace Logman\Tests;

use Logman\LogmanLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

/**
 * Registers the package the way a Symfony app does (resource loading with autowire and
 * autoconfigure) and checks that LoggerInterface resolves to a configured LogmanLogger.
 */
final class SymfonyContainerTest extends TestCase
{
    public function testLoggerInterfaceIsAliasedAndConfiguredFromEnv(): void
    {
        $_SERVER['LOGMAN_URL'] = 'https://logs.example.com/';
        $_SERVER['LOGMAN_TOKEN'] = 'lgm_from_env';
        $_SERVER['LOGMAN_APP'] = 'shop';
        unset($_SERVER['LOGMAN_CHANNEL'], $_SERVER['LOGMAN_TIMEOUT']);

        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(__DIR__));
        $prototype = (new Definition())->setAutowired(true)->setAutoconfigured(true);
        $loader->registerClasses($prototype, 'Logman\\', \dirname(__DIR__) . '/src/*');
        $container->getAlias(LoggerInterface::class)->setPublic(true);
        $container->compile(true);

        $logger = $container->get(LoggerInterface::class);
        self::assertInstanceOf(LogmanLogger::class, $logger);

        $serverUrl = (new \ReflectionProperty(LogmanLogger::class, 'serverUrl'))->getValue($logger);
        $token = (new \ReflectionProperty(LogmanLogger::class, 'token'))->getValue($logger);
        $app = (new \ReflectionProperty(LogmanLogger::class, 'app'))->getValue($logger);
        $channel = (new \ReflectionProperty(LogmanLogger::class, 'channel'))->getValue($logger);
        $timeout = (new \ReflectionProperty(LogmanLogger::class, 'timeout'))->getValue($logger);

        self::assertSame('https://logs.example.com', $serverUrl);
        // A value class, not a service.
        self::assertFalse($container->has(\Logman\BrowserGrant::class));
        self::assertSame('lgm_from_env', $token);
        self::assertSame('shop', $app);
        self::assertNull($channel);
        self::assertSame(2.0, $timeout);
    }
}

<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Tests\Unit\Service;

use Maidemde\TypovigilAgent\Service\HubConnection;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Registry;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class HubConnectionTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    /** @var array<string, mixed> */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = str_repeat('a', 96);
        $this->useContext('Production');
    }

    protected function tearDown(): void
    {
        putenv('TYPOVIGIL_AGENT_HUB_URL');
        putenv('TYPOVIGIL_AGENT_TOKEN');
        unset($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']);
        parent::tearDown();
    }

    public function testStoredConnectionIsReadBackButNotStoredReadable(): void
    {
        $connection = $this->connection();
        self::assertNull($connection->resolve());

        $connection->store('https://hub.example.com', 'secret-token');

        self::assertSame(['https://hub.example.com', 'secret-token'], $connection->resolve());
        self::assertStringNotContainsString('secret-token', (string)base64_decode($this->stored['connection']));
    }

    public function testEnvironmentWinsOverStoredConnection(): void
    {
        $connection = $this->connection();
        $connection->store('https://stored.example.com', 'stored');
        putenv('TYPOVIGIL_AGENT_HUB_URL=https://env.example.com');
        self::assertSame(['https://stored.example.com', 'stored'], $connection->resolve(), 'half an environment is none');

        putenv('TYPOVIGIL_AGENT_TOKEN=env');
        self::assertSame(['https://env.example.com', 'env'], $connection->resolve());
    }

    public function testCopiedDatabaseDoesNotReportFromAnotherContext(): void
    {
        $connection = $this->connection();
        $connection->store('https://hub.example.com', 'secret');

        $this->useContext('Production/Live');
        self::assertNotNull($connection->resolve());

        $this->useContext('Development/Ddev');
        self::assertNull($connection->resolve());
    }

    public function testStoredConnectionIsUselessWithoutTheEncryptionKey(): void
    {
        $connection = $this->connection();
        $connection->store('https://hub.example.com', 'secret');
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = str_repeat('b', 96);

        self::assertNull($connection->resolve());
    }

    private function connection(): HubConnection
    {
        $registry = $this->createStub(Registry::class);
        $registry->method('get')->willReturnCallback(fn(string $namespace, string $key, mixed $default = null): mixed => $this->stored[$key] ?? $default);
        $registry->method('set')->willReturnCallback(function (string $namespace, string $key, mixed $value): void {
            $this->stored[$key] = $value;
        });

        return new HubConnection($registry);
    }

    private function useContext(string $context): void
    {
        Environment::initialize(
            new ApplicationContext($context),
            Environment::isCli(),
            Environment::isComposerMode(),
            Environment::getProjectPath(),
            Environment::getPublicPath(),
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }
}

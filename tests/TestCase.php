<?php

namespace LaravelGraphApiMailDriver\Tests;

use LaravelGraphApiMailDriver\AccessTokenManager;
use LaravelGraphApiMailDriver\GraphApiMailServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use ReflectionProperty;

abstract class TestCase extends Orchestra{

    protected const CLIENT_SECRET = 'super-secret-client-secret';

    protected function setUp(): void{

        parent::setUp();

        $this->resetTokenManager();
    }

    protected function tearDown(): void{

        $this->resetTokenManager();

        parent::tearDown();
    }

    protected function getPackageProviders($app): array{

        return [GraphApiMailServiceProvider::class];
    }

    protected function defineEnvironment($app): void{

        $app['config']->set('mail.default', 'microsoft-graph-api');
        $app['config']->set('mail.mailers.microsoft-graph-api', $this->mailerConfig());
    }

    protected function mailerConfig(): array{

        return [
            'transport'       => 'microsoft-graph-api',
            'client_id'       => 'client-id',
            'client_secret'   => self::CLIENT_SECRET,
            'tenant_id'       => 'tenant-id',
            'saveToSentItems' => true,
        ];
    }

    private function resetTokenManager(): void{

        (new ReflectionProperty(AccessTokenManager::class, 'instance'))->setValue(null, null);
    }
}

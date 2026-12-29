<?php

declare(strict_types=1);

use PhpOpcua\Client\Client;
use PhpOpcua\SessionManager\Client\ManagedClient;
use PhpOpcua\SessionManager\Daemon\CommandHandler;
use PhpOpcua\SessionManager\Daemon\SessionStore;
use PhpOpcua\SessionManager\Tests\Integration\Helpers\TestHelper;

beforeAll(fn () => TestHelper::startDaemon());
afterAll(fn () => TestHelper::stopDaemon());

describe('Core v4.7.0 options through the daemon', function () {

    it('connects and reads with the options set', function () {
        $client = (new ManagedClient(TestHelper::SOCKET_PATH))
            ->setOperationRetries(write: 0, call: 0)
            ->setMaxMessageSize(8 * 1024 * 1024)
            ->setMaxPages(500, 5);
        try {
            $client->connect(TestHelper::ENDPOINT_NO_SECURITY);
            expect($client->read('i=2259')->getValue())->toBe(0);
            expect($client->browseAll('i=2253'))->not->toBeEmpty();
        } finally {
            $client->disconnect();
        }
    })->group('integration');

    it('configures the client of the session', function () {
        $store = new SessionStore();
        $handler = new CommandHandler($store);
        $config = ['operationRetries' => ['write' => 0, 'call' => 2], 'maxMessageSize' => 500000, 'maxPages' => 20, 'maxEmptyPages' => 3];
        $opened = $handler->handle(['command' => 'open', 'endpointUrl' => TestHelper::ENDPOINT_NO_SECURITY, 'config' => $config]);
        $client = $store->get($opened['data']['sessionId'])->client;
        try {
            $property = fn (string $name) => (new ReflectionProperty(Client::class, $name))->getValue($client);

            expect($property('operationRetries'))->toBe(['write' => 0, 'call' => 2]);
            expect($property('maxMessageSize'))->toBe(500000);
            expect([$client->getMaxPages(), $client->getMaxEmptyPages()])->toBe([20, 3]);
        } finally {
            $client->disconnect();
        }
    })->group('integration');

    it('reports a forced new session as not reused', function () {
        $first = (new ManagedClient(TestHelper::SOCKET_PATH))->setTimeout(7.0);
        $second = (new ManagedClient(TestHelper::SOCKET_PATH))->setTimeout(7.0);
        try {
            $first->connect(TestHelper::ENDPOINT_NO_SECURITY);
            $second->connect(TestHelper::ENDPOINT_NO_SECURITY);
            expect($second->wasSessionReused())->toBeTrue();
            $second->connectForceNew(TestHelper::ENDPOINT_NO_SECURITY);
            expect($second->wasSessionReused())->toBeFalse();
            expect($second->getSessionId())->not->toBe($first->getSessionId());
        } finally {
            $first->disconnect();
            $second->disconnect();
        }
    })->group('integration');
});

<?php

declare(strict_types=1);

use PhpOpcua\Client\Client;
use PhpOpcua\Client\Exception\ConnectionException;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\DataValue;
use PhpOpcua\Client\Types\Variant;
use PhpOpcua\SessionManager\Client\ManagedClient;
use PhpOpcua\SessionManager\Client\SocketConnection;
use PhpOpcua\SessionManager\Daemon\AutoPublisher;
use PhpOpcua\SessionManager\Daemon\CommandHandler;
use PhpOpcua\SessionManager\Daemon\Session;
use PhpOpcua\SessionManager\Daemon\SessionConfig;
use PhpOpcua\SessionManager\Daemon\SessionStore;

function managedConfig(ManagedClient $client): array
{
    return (new ReflectionProperty($client, 'config'))->getValue($client);
}

/**
 * @return array{result: array, calls: int, reconnects: int}
 */
function queryAfterLostResponse(Client&PHPUnit\Framework\MockObject\Stub $client, string $method, array $params, array $config): array
{
    $calls = 0;
    $reconnects = 0;
    $connected = true;
    $client->method('isConnected')->willReturnCallback(function () use (&$connected) {
        return $connected;
    });
    $client->method('reconnect')->willReturnCallback(function () use (&$reconnects, &$connected) {
        $reconnects++;
        $connected = true;
    });
    $answer = function () use (&$calls, &$connected, $method) {
        $calls++;
        if (! $connected || $calls === 1) {
            $connected = false;
            throw new ConnectionException('Response lost');
        }

        return $method === 'read' ? new DataValue(new Variant(BuiltinType::Int32, 1), 0) : 0;
    };
    $client->method('read')->willReturnCallback($answer);
    $client->method('write')->willReturnCallback($answer);
    $client->method('deleteSubscription')->willReturnCallback($answer);
    $client->method('call')->willReturnCallback(function () use ($answer) {
        $answer();

        return new PhpOpcua\Client\Module\ReadWrite\CallResult(0, [], []);
    });

    $store = new SessionStore();
    $store->create(new Session('s1', $client, 'opc.tcp://localhost:4840', $config, microtime(true)));
    $result = (new CommandHandler($store))->handle(['command' => 'query', 'sessionId' => 's1', 'method' => $method, 'params' => $params]);

    return ['result' => $result, 'calls' => $calls, 'reconnects' => $reconnects];
}

dataset('operations', [
    'read' => ['read', [['ns' => 0, 'id' => 2259, 'type' => 'numeric'], 13]],
    'write' => ['write', [['ns' => 0, 'id' => 1, 'type' => 'numeric'], 5, 6]],
    'call' => ['call', [['ns' => 0, 'id' => 1, 'type' => 'numeric'], ['ns' => 0, 'id' => 2, 'type' => 'numeric'], []]],
]);

describe('Calls repeated by the daemon after a recovery', function () {

    it('repeats the call when no limit is set', function (string $method, array $params) {
        $run = queryAfterLostResponse($this->createStub(Client::class), $method, $params, []);

        expect($run['result']['success'])->toBeTrue();
        expect($run['calls'])->toBe(2);
    })->with('operations');

    it('recovers the session without repeating the call when its limit is 0', function (string $method, array $params) {
        $run = queryAfterLostResponse($this->createStub(Client::class), $method, $params, ['operationRetries' => [$method => 0]]);

        expect($run['result']['success'])->toBeFalse();
        expect($run['result']['error']['type'])->toBe('ConnectionException');
        expect($run['calls'])->toBe(1);
        expect($run['reconnects'])->toBe(1);
    })->with('operations');

    it('repeats the operations whose limit is not 0', function () {
        $config = ['operationRetries' => ['write' => 0, 'call' => 2]];

        expect(queryAfterLostResponse($this->createStub(Client::class), 'read', [['ns' => 0, 'id' => 2259, 'type' => 'numeric'], 13], $config)['calls'])->toBe(2);
        expect(queryAfterLostResponse($this->createStub(Client::class), 'call', [['ns' => 0, 'id' => 1, 'type' => 'numeric'], ['ns' => 0, 'id' => 2, 'type' => 'numeric'], []], $config)['calls'])->toBe(2);
        expect(queryAfterLostResponse($this->createStub(Client::class), 'deleteSubscription', [7], $config)['calls'])->toBe(2);
    });

    it('recovers a connection already known as lost before sending the write', function () {
        $sent = 0;
        $connected = false;
        $client = $this->createStub(Client::class);
        $client->method('isConnected')->willReturnCallback(function () use (&$connected) {
            return $connected;
        });
        $client->method('reconnect')->willReturnCallback(function () use (&$connected) {
            $connected = true;
        });
        $client->method('write')->willReturnCallback(function () use (&$sent, &$connected) {
            $connected || throw new ConnectionException('Not connected');
            $sent++;

            return 0;
        });
        $store = new SessionStore();
        $store->create(new Session('s1', $client, 'opc.tcp://localhost:4840', ['operationRetries' => ['write' => 0]], microtime(true)));

        $result = (new CommandHandler($store))->handle([
            'command' => 'query', 'sessionId' => 's1', 'method' => 'write',
            'params' => [['ns' => 0, 'id' => 1, 'type' => 'numeric'], 5, 6],
        ]);

        expect($result['success'])->toBeTrue();
        expect($sent)->toBe(1);
    });

    it('applies the limit of method calls to module methods', function (string $method, bool $repeated) {
        $session = new Session('s1', $this->createStub(Client::class), 'opc.tcp://localhost:4840', ['operationRetries' => ['call' => 0]], 0.0);

        $mayRepeat = (new ReflectionMethod(CommandHandler::class, 'mayRepeat'))->invoke(new CommandHandler(new SessionStore()), $session, $method);

        expect($mayRepeat)->toBe($repeated);
    })->with([['writeFile', false], ['customModuleMethod', false], ['browse', true], ['read', true]]);
});

describe('Core v4.7.0 options', function () {

    it('sends the options to the daemon', function () {
        $client = (new ManagedClient())->setOperationRetries(write: 0, call: 0)->setMaxMessageSize(1024)->setMaxPages(20, 3);

        expect(managedConfig($client))->toBe([
            'operationRetries' => ['write' => 0, 'call' => 0],
            'maxMessageSize' => 1024,
            'maxPages' => 20,
            'maxEmptyPages' => 3,
        ]);
    });

    it('refuses negative limits', function (string $method, array $arguments) {
        (new ManagedClient())->$method(...$arguments);
    })->with([
        'retries' => ['setOperationRetries', ['write' => -1]],
        'size' => ['setMaxMessageSize', [-1]],
        'pages' => ['setMaxPages', [-1]],
        'empty pages' => ['setMaxPages', [1, -1]],
    ])->throws(InvalidArgumentException::class, 'cannot be negative');

    it('keeps the options in the session key, whatever the order of the operations', function () {
        $a = SessionConfig::fromArray(['operationRetries' => ['call' => 0, 'write' => '1', 'other' => 5], 'maxMessageSize' => 10, 'maxPages' => 2, 'maxEmptyPages' => 1]);
        $b = SessionConfig::fromArray(['operationRetries' => ['write' => 1, 'call' => 0], 'maxMessageSize' => 10, 'maxPages' => 2, 'maxEmptyPages' => 1]);

        expect($a->sanitized()->toArray())->toBe($b->sanitized()->toArray())->toBe([
            'operationRetries' => ['write' => 1, 'call' => 0],
            'maxMessageSize' => 10,
            'maxPages' => 2,
            'maxEmptyPages' => 1,
        ]);
        expect(SessionConfig::fromArray(['operationRetries' => []])->operationRetries)->toBeNull();
        expect(SessionConfig::fromArray(['operationRetries' => 'x'])->operationRetries)->toBeNull();
    });
});

describe('Sessions and secrets', function () {

    it('stops auto-publish when the session is closed', function () {
        $store = new SessionStore();
        $store->create(new Session('s1', $this->createStub(Client::class), 'opc.tcp://localhost:4840', [], microtime(true)));
        $publisher = $this->createMock(AutoPublisher::class);
        $publisher->expects($this->once())->method('stopSession')->with('s1');
        $handler = new CommandHandler($store);
        $handler->setAutoPublisher($publisher);

        expect($handler->handle(['command' => 'close', 'sessionId' => 's1'])['success'])->toBeTrue();
    });

    it('hides the credentials in stack traces', function () {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            $client = (new ManagedClient('/nonexistent/daemon.sock', authToken: 'T0ken-secret'))->setUserCredentials('operator', 'S3cret-Password');
            $client->connect('opc.tcp://localhost:4840');
        } catch (Throwable $e) {
            $trace = print_r(array_map(fn (array $frame) => array_filter($frame['args'] ?? [], fn ($arg) => is_scalar($arg) || is_array($arg)), $e->getTrace()), true);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        expect($trace)->toContain('/nonexistent/daemon.sock')->not->toContain('S3cret-Password')->not->toContain('T0ken-secret');
    });
});

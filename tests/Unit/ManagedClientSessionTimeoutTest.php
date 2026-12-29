<?php

declare(strict_types=1);

use PhpOpcua\SessionManager\Client\ManagedClient;

describe('ManagedClient session timeout', function () {

    it('requests 120 s by default and forwards a configured value to the daemon config', function () {
        $client = new ManagedClient('/tmp/opcua-session-manager-test-unused.sock');
        expect($client->getSessionTimeout())->toBe(120000.0);

        expect($client->setSessionTimeout(15000.0))->toBe($client);
        expect($client->getSessionTimeout())->toBe(15000.0);

        $config = (fn () => $this->config)->call($client);
        expect($config['sessionTimeout'])->toBe(15000.0);
    });

    it('forwards the expired session recreation flag to the daemon config', function () {
        $client = new ManagedClient('/tmp/opcua-session-manager-test-unused.sock');

        expect($client->setRecreateExpiredSession(false))->toBe($client);

        $config = (fn () => $this->config)->call($client);
        expect($config['recreateExpiredSession'])->toBeFalse();
    });

    it('forwards the security token renewal flag to the daemon config', function () {
        $client = new ManagedClient('/tmp/opcua-session-manager-test-unused.sock');

        expect($client->setRenewSecurityToken(false))->toBe($client);

        $config = (fn () => $this->config)->call($client);
        expect($config['renewSecurityToken'])->toBeFalse();
    });

    it('forwards the session reactivation flag to the daemon config', function () {
        $client = new ManagedClient('/tmp/opcua-session-manager-test-unused.sock');

        expect($client->setReactivateSession(false))->toBe($client);

        $config = (fn () => $this->config)->call($client);
        expect($config['reactivateSession'])->toBeFalse();
    });

    it('reports no automatic retry by default, even with an open session', function () {
        $client = new ManagedClient('/tmp/opcua-session-manager-test-unused.sock');
        expect($client->getAutoRetry())->toBe(0);

        (fn () => $this->sessionId = 'open-session')->call($client);
        expect($client->getAutoRetry())->toBe(0);

        $client->setAutoRetry(2);
        expect($client->getAutoRetry())->toBe(2);
    });
});

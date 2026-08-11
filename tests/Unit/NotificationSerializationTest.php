<?php

declare(strict_types=1);

use PhpOpcua\Client\Module\Subscription\DataChangeNotification;
use PhpOpcua\Client\Module\Subscription\EventNotification;
use PhpOpcua\Client\Module\Subscription\PublishResult;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\DataValue;
use PhpOpcua\Client\Types\EndpointDescription;
use PhpOpcua\Client\Types\Variant;
use PhpOpcua\SessionManager\Client\ManagedClient;
use PhpOpcua\SessionManager\Daemon\SessionConfig;
use PhpOpcua\SessionManager\Exception\SerializationException;
use PhpOpcua\SessionManager\Serialization\TypeSerializer;

describe('TypeSerializer — v4.5.0 notification objects', function () {

    beforeEach(function () {
        $this->serializer = new TypeSerializer();
    });

    describe('DataChangeNotification', function () {

        it('serializes via generic serialize dispatch', function () {
            $notification = new DataChangeNotification(
                7,
                new DataValue(new Variant(BuiltinType::Double, 42.5), 0),
            );

            $serialized = $this->serializer->serialize($notification);

            expect($serialized['type'])->toBe('DataChange');
            expect($serialized['clientHandle'])->toBe(7);
            expect($serialized['dataValue']['value'])->toBe(42.5);
            expect($serialized['dataValue']['type'])->toBe(BuiltinType::Double->value);
        });

        it('roundtrips through deserializeNotification', function () {
            $notification = new DataChangeNotification(
                3,
                new DataValue(new Variant(BuiltinType::Int32, 1234), 0),
            );

            $restored = $this->serializer->deserializeNotification(
                $this->serializer->serializeDataChangeNotification($notification),
            );

            expect($restored)->toBeInstanceOf(DataChangeNotification::class);
            expect($restored->clientHandle)->toBe(3);
            expect($restored->dataValue)->toBeInstanceOf(DataValue::class);
            expect($restored->dataValue->getValue())->toBe(1234);
        });

    });

    describe('EventNotification', function () {

        it('serializes via generic serialize dispatch', function () {
            $notification = new EventNotification(9, [
                new Variant(BuiltinType::String, 'Overheating'),
                new Variant(BuiltinType::UInt16, 500),
            ]);

            $serialized = $this->serializer->serialize($notification);

            expect($serialized['type'])->toBe('Event');
            expect($serialized['clientHandle'])->toBe(9);
            expect($serialized['eventFields'])->toHaveCount(2);
            expect($serialized['eventFields'][0]['value'])->toBe('Overheating');
            expect($serialized['eventFields'][1]['value'])->toBe(500);
        });

        it('roundtrips through deserializeNotification', function () {
            $notification = new EventNotification(4, [
                new Variant(BuiltinType::String, 'Message'),
            ]);

            $restored = $this->serializer->deserializeNotification(
                $this->serializer->serializeEventNotification($notification),
            );

            expect($restored)->toBeInstanceOf(EventNotification::class);
            expect($restored->clientHandle)->toBe(4);
            expect($restored->eventFields)->toHaveCount(1);
            expect($restored->eventFields[0])->toBeInstanceOf(Variant::class);
            expect($restored->eventFields[0]->value)->toBe('Message');
        });

        it('roundtrips an event with no fields', function () {
            $restored = $this->serializer->deserializeNotification(
                $this->serializer->serializeEventNotification(new EventNotification(1, [])),
            );

            expect($restored->eventFields)->toBe([]);
        });

    });

    describe('unknown discriminator', function () {

        it('throws SerializationException on an unrecognised notification type', function () {
            expect(fn () => $this->serializer->deserializeNotification(['type' => 'Wat']))
                ->toThrow(SerializationException::class);
        });

        it('throws SerializationException when the discriminator is missing', function () {
            expect(fn () => $this->serializer->deserializeNotification(['clientHandle' => 1]))
                ->toThrow(SerializationException::class);
        });

    });

    describe('PublishResult roundtrip', function () {

        it('restores mixed notifications as typed objects', function () {
            $result = new PublishResult(
                12,
                34,
                true,
                [
                    new DataChangeNotification(1, new DataValue(new Variant(BuiltinType::Boolean, true), 0)),
                    new EventNotification(2, [new Variant(BuiltinType::String, 'evt')]),
                ],
                [30, 31, 32],
            );

            $serialized = $this->serializer->serializePublishResult($result);
            $restored = $this->serializer->deserializePublishResult($serialized);

            expect($restored->subscriptionId)->toBe(12);
            expect($restored->sequenceNumber)->toBe(34);
            expect($restored->moreNotifications)->toBeTrue();
            expect($restored->availableSequenceNumbers)->toBe([30, 31, 32]);
            expect($restored->notifications)->toHaveCount(2);
            expect($restored->notifications[0])->toBeInstanceOf(DataChangeNotification::class);
            expect($restored->notifications[0]->dataValue->getValue())->toBeTrue();
            expect($restored->notifications[1])->toBeInstanceOf(EventNotification::class);
            expect($restored->notifications[1]->eventFields[0]->value)->toBe('evt');
        });

        it('restores an empty notification list', function () {
            $restored = $this->serializer->deserializePublishResult(
                $this->serializer->serializePublishResult(new PublishResult(1, 1, false, [], [])),
            );

            expect($restored->notifications)->toBe([]);
        });

        it('decodes the pre-v4.5 wire shape emitted by a v4.4 daemon', function () {
            $legacy = [
                'subscriptionId' => 5,
                'sequenceNumber' => 6,
                'moreNotifications' => false,
                'notifications' => [
                    [
                        'type' => 'DataChange',
                        'clientHandle' => 11,
                        'dataValue' => [
                            'value' => 3.25,
                            'type' => BuiltinType::Double->value,
                            'dimensions' => null,
                            'statusCode' => 0,
                            'sourceTimestamp' => null,
                            'serverTimestamp' => null,
                        ],
                    ],
                ],
                'availableSequenceNumbers' => [],
            ];

            $restored = $this->serializer->deserializePublishResult($legacy);

            expect($restored->notifications[0])->toBeInstanceOf(DataChangeNotification::class);
            expect($restored->notifications[0]->clientHandle)->toBe(11);
            expect($restored->notifications[0]->dataValue->getValue())->toBe(3.25);
        });

    });

});

describe('TypeSerializer — v4.5.0 EndpointDescription applicationUri', function () {

    beforeEach(function () {
        $this->serializer = new TypeSerializer();
    });

    it('roundtrips a populated applicationUri', function () {
        $endpoint = new EndpointDescription(
            'opc.tcp://localhost:4840',
            'certbytes',
            3,
            'http://opcfoundation.org/UA/SecurityPolicy#Basic256Sha256',
            [],
            'http://opcfoundation.org/UA-Profile/Transport/uatcp-uasc-uabinary',
            2,
            'urn:localhost:UA:Server',
        );

        $serialized = $this->serializer->serializeEndpointDescription($endpoint);

        expect($serialized['applicationUri'])->toBe('urn:localhost:UA:Server');

        $restored = $this->serializer->deserializeEndpointDescription($serialized);

        expect($restored->applicationUri)->toBe('urn:localhost:UA:Server');
    });

    it('keeps applicationUri null when the endpoint does not declare one', function () {
        $endpoint = new EndpointDescription('opc.tcp://localhost:4840', null, 1, '', [], '', 0);

        $restored = $this->serializer->deserializeEndpointDescription(
            $this->serializer->serializeEndpointDescription($endpoint),
        );

        expect($restored->applicationUri)->toBeNull();
    });

    it('deserializes a pre-v4.5 payload that carries no applicationUri key', function () {
        $restored = $this->serializer->deserializeEndpointDescription([
            'endpointUrl' => 'opc.tcp://localhost:4840',
            'serverCertificate' => null,
            'securityMode' => 1,
            'securityPolicyUri' => '',
            'securityLevel' => 0,
            'transportProfileUri' => '',
            'userIdentityTokens' => [],
        ]);

        expect($restored->applicationUri)->toBeNull();
    });

});

describe('verifyApplicationUri configuration', function () {

    it('is absent from SessionConfig by default', function () {
        expect((new SessionConfig())->verifyApplicationUri)->toBeNull();
        expect(SessionConfig::fromArray([])->toArray())->not->toHaveKey('verifyApplicationUri');
    });

    it('roundtrips through SessionConfig::fromArray / toArray', function () {
        $config = SessionConfig::fromArray(['verifyApplicationUri' => false]);

        expect($config->verifyApplicationUri)->toBeFalse();
        expect($config->toArray()['verifyApplicationUri'])->toBeFalse();
    });

    it('survives SessionConfig::sanitized()', function () {
        $config = SessionConfig::fromArray(['verifyApplicationUri' => false, 'password' => 'secret']);
        $sanitized = $config->sanitized();

        expect($sanitized->verifyApplicationUri)->toBeFalse();
        expect($sanitized->password)->toBeNull();
    });

    it('is set fluently on ManagedClient', function () {
        $client = new ManagedClient();

        expect($client->verifyApplicationUri(false))->toBe($client);
        expect($client->verifyApplicationUri())->toBe($client);
    });

});

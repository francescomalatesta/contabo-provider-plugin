<?php

use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Contabo;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Plugin;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
});

test('the plugin registers Contabo as a server provider', function (): void {
    $provider = config('server-provider.providers.contabo');

    expect($provider)->not->toBeNull()
        ->and($provider['label'])->toBe('Contabo')
        ->and($provider['handler'])->toBe(Contabo::class)
        ->and($provider['default_user'])->toBe('root')
        ->and($provider['debian_default_user'])->toBe('root')
        ->and($provider['provision_timeout'])->toBe(900)
        ->and($provider['operating_systems'])->toBe(config('core.operating_systems'))
        ->and($provider['operating_systems'])->toContain('debian_12', 'debian_13', 'ubuntu_24');
});

test('the credentials form asks for the four Contabo API credentials, secrets as passwords', function (): void {
    $fields = collect(config('server-provider.providers.contabo.form'))->keyBy('name');

    expect($fields['client_id']['type'])->toBe('text')
        ->and($fields['client_secret']['type'])->toBe('password')
        ->and($fields['api_user']['type'])->toBe('text')
        ->and($fields['api_password']['type'])->toBe('password');
});

test('the create form offers the contract periods and an existing instance', function (): void {
    $fields = collect(config('server-provider.providers.contabo.create_form'))->keyBy('name');

    expect($fields['period']['type'])->toBe('select')
        ->and($fields['period']['options'])->toBe(['1', '12', '24'])
        ->and($fields['period']['default'])->toBe('1')
        ->and($fields['existing_instance_id']['type'])->toBe('text')
        ->and($fields['contabo_contract_notice']['type'])->toBe('alert');
});

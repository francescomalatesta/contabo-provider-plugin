<?php

use App\Enums\OperatingSystem;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\Catalog;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\tests\Support\ContaboFake;
use Tests\TestCase;

uses(TestCase::class);

test('every operating system Vito offers resolves to its standard image', function (string $os): void {
    expect(Catalog::imageIdFor(OperatingSystem::from($os), ContaboFake::images()))
        ->toBe(ContaboFake::IMAGES[$os]);
})->with(array_keys(ContaboFake::IMAGES));

test('the image fixtures cover every operating system Vito offers', function (): void {
    expect(array_keys(ContaboFake::IMAGES))->toEqualCanonicalizing(config('core.operating_systems'));
});

test('images for other systems, GPUs and custom uploads are never picked', function (): void {
    $images = array_values(array_filter(
        ContaboFake::images(),
        fn (array $image): bool => $image['imageId'] !== ContaboFake::IMAGES['ubuntu_24'],
    ));

    expect(Catalog::imageIdFor(OperatingSystem::UBUNTU24, $images))->toBeNull();
});

test('a version is matched as a whole number', function (): void {
    $images = [
        ['imageId' => 'debian-130', 'name' => 'debian-130', 'osType' => 'Linux', 'standardImage' => true],
        ['imageId' => 'ubuntu-124', 'name' => 'ubuntu-124.04', 'osType' => 'Linux', 'standardImage' => true],
    ];

    expect(Catalog::imageIdFor(OperatingSystem::DEBIAN13, $images))->toBeNull()
        ->and(Catalog::imageIdFor(OperatingSystem::UBUNTU24, $images))->toBeNull();
});

test('the description and the version field are used when the name has no version', function (): void {
    $images = [
        ['imageId' => 'by-description', 'name' => 'Debian', 'description' => 'Debian 12 (bookworm)', 'osType' => 'Linux'],
        ['imageId' => 'by-version', 'name' => 'ubuntu', 'description' => 'Ubuntu LTS', 'version' => '26.04', 'osType' => 'Linux'],
    ];

    expect(Catalog::imageIdFor(OperatingSystem::DEBIAN12, $images))->toBe('by-description')
        ->and(Catalog::imageIdFor(OperatingSystem::UBUNTU26, $images))->toBe('by-version');
});

test('the plans are the documented products, labelled with their disk', function (): void {
    $plans = Catalog::plans();

    expect($plans)->toHaveCount(22)
        ->and($plans['V153'])->toBe(['label' => 'Cloud VPS 4 — 100 GB SSD (V153)', 'available' => true])
        ->and(array_keys($plans))->toContain('V159', 'V105', 'V16');
});

test('the regions are the ones instance creation accepts', function (): void {
    expect(array_keys(Catalog::regions()))
        ->toEqualCanonicalizing(['EU', 'US-central', 'US-east', 'US-west', 'SIN', 'UK', 'AUS', 'JPN', 'IND']);
});

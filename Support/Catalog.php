<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support;

use App\Enums\OperatingSystem;

/**
 * Static data about Contabo that the API does not expose as a catalogue.
 *
 * Update this class when Contabo changes its products or regions.
 */
final class Catalog
{
    /**
     * Contract periods accepted by POST /v1/compute/instances, in months.
     *
     * @var array<int, string>
     */
    public const PERIODS = ['1', '12', '24'];

    public const DEFAULT_PERIOD = 1;

    /**
     * Regions accepted by POST /v1/compute/instances.
     *
     * @return array<string, string>
     */
    public static function regions(): array
    {
        return [
            'EU' => 'European Union',
            'UK' => 'United Kingdom',
            'US-central' => 'United States (Central)',
            'US-east' => 'United States (East)',
            'US-west' => 'United States (West)',
            'SIN' => 'Asia (Singapore)',
            'JPN' => 'Asia (Japan)',
            'IND' => 'Asia (India)',
            'AUS' => 'Australia',
        ];
    }

    /**
     * Products documented in the API reference of POST /v1/compute/instances.
     *
     * @return array<string, array{name: string, disk: string}>
     */
    public static function products(): array
    {
        return [
            'V153' => ['name' => 'Cloud VPS 4', 'disk' => '100 GB SSD'],
            'V154' => ['name' => 'Cloud VPS 6', 'disk' => '200 GB SSD'],
            'V155' => ['name' => 'Cloud VPS 8', 'disk' => '300 GB SSD'],
            'V156' => ['name' => 'Cloud VPS 12', 'disk' => '400 GB SSD'],
            'V157' => ['name' => 'Cloud VPS 16', 'disk' => '500 GB SSD'],
            'V158' => ['name' => 'Cloud VPS 18', 'disk' => '600 GB SSD'],
            'V159' => ['name' => 'Cloud VPS Plus 4', 'disk' => '150 GB NVMe'],
            'V160' => ['name' => 'Cloud VPS Plus 6', 'disk' => '300 GB NVMe'],
            'V161' => ['name' => 'Cloud VPS Plus 8', 'disk' => '450 GB NVMe'],
            'V162' => ['name' => 'Cloud VPS Plus 12', 'disk' => '600 GB NVMe'],
            'V163' => ['name' => 'Cloud VPS Plus 16', 'disk' => '750 GB NVMe'],
            'V164' => ['name' => 'Cloud VPS Plus 18', 'disk' => '900 GB NVMe'],
            'V93' => ['name' => 'VPS 10 Storage', 'disk' => '300 GB SSD'],
            'V96' => ['name' => 'VPS 20 Storage', 'disk' => '400 GB SSD'],
            'V99' => ['name' => 'VPS 30 Storage', 'disk' => '1000 GB SSD'],
            'V102' => ['name' => 'VPS 40 Storage', 'disk' => '1200 GB SSD'],
            'V105' => ['name' => 'VPS 50 Storage', 'disk' => '1400 GB SSD'],
            'V8' => ['name' => 'VDS S', 'disk' => '180 GB NVMe'],
            'V9' => ['name' => 'VDS M', 'disk' => '240 GB NVMe'],
            'V10' => ['name' => 'VDS L', 'disk' => '360 GB NVMe'],
            'V11' => ['name' => 'VDS XL', 'disk' => '480 GB NVMe'],
            'V16' => ['name' => 'VDS XXL', 'disk' => '720 GB NVMe'],
        ];
    }

    /**
     * @return array<string, array{label: string, available: bool}>
     */
    public static function plans(): array
    {
        $plans = [];

        foreach (self::products() as $id => $product) {
            $plans[$id] = [
                'label' => sprintf('%s — %s (%s)', $product['name'], $product['disk'], $id),
                'available' => true,
            ];
        }

        return $plans;
    }

    /**
     * Pick the standard image for an operating system.
     *
     * Contabo names its images freely (for example "ubuntu-24.04"), so the match looks for the
     * distribution and the version in the name first, then in the description, then in the
     * version field, and skips images that are not Linux or that target GPUs.
     *
     * @param  array<int, array<string, mixed>>  $images
     */
    public static function imageIdFor(OperatingSystem $os, array $images): ?string
    {
        $distro = strtolower($os->getDistro());
        $version = $os->getVersion();

        $candidates = array_values(array_filter(
            $images,
            fn (array $image): bool => ($image['standardImage'] ?? true) === true
                && strtolower((string) ($image['osType'] ?? 'linux')) === 'linux'
                && ($image['gpu'] ?? false) !== true
                && is_string($image['imageId'] ?? null)
                && str_contains(strtolower(($image['name'] ?? '').' '.($image['description'] ?? '')), $distro),
        ));

        foreach (['name', 'description', 'version'] as $field) {
            foreach ($candidates as $image) {
                if (self::hasVersion((string) ($image[$field] ?? ''), $version)) {
                    return $image['imageId'];
                }
            }
        }

        return null;
    }

    private static function hasVersion(string $value, string $version): bool
    {
        // Match "24.04" but not inside "124.04", and "13" but not inside "130" or "2.13".
        $pattern = '/(?<![0-9.])'.preg_quote($version, '/').'(?![0-9])/';

        return preg_match($pattern, $value) === 1;
    }
}

<?php

/*
 * Read-only check of a real Contabo account, run inside the Vito instance where the plugin is
 * installed and a Contabo provider is connected:
 *
 *   php artisan tinker --execute="require '/path/to/contabo-provider-plugin/scripts/probe.php';"
 *
 * Set CONTABO_PROVIDER_ID to pick a provider when more than one is connected. Nothing is created,
 * changed or deleted: it requests a token, lists images and data centers, and reads an instance
 * ID that does not exist to show the format of an error.
 */

use App\Enums\OperatingSystem;
use App\Models\ServerProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api\ContaboClient;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\Catalog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

$providerId = getenv('CONTABO_PROVIDER_ID');
$provider = ServerProvider::query()
    ->where('provider', 'contabo')
    ->when($providerId, fn ($query) => $query->whereKey((int) $providerId))
    ->first();

if ($provider === null) {
    echo "No Contabo provider found. Connect one in Settings > Server Providers first.\n";

    return;
}

$credentials = $provider->getCredentials();
echo "Provider #{$provider->id} ({$provider->profile})\n\n";

// 1. Token lifetime.
$token = Http::asForm()->post(ContaboClient::AUTH_URL, [
    'grant_type' => 'password',
    'client_id' => $credentials['client_id'],
    'client_secret' => $credentials['client_secret'],
    'username' => $credentials['api_user'],
    'password' => $credentials['api_password'],
]);
echo "1. Token: HTTP {$token->status()}, expires_in=".json_encode($token->json('expires_in'))
    .', refresh_expires_in='.json_encode($token->json('refresh_expires_in'))."\n\n";

$client = new ContaboClient($credentials, 'vito-probe');

// 2. Standard images and the image each Vito OS resolves to.
$images = $client->standardImages();
echo '2. Standard images ('.count($images)."):\n";
foreach ($images as $image) {
    printf("   %-38s %-28s %-10s %-8s %s\n",
        $image['imageId'] ?? '?',
        $image['name'] ?? '',
        $image['version'] ?? '',
        $image['osType'] ?? '',
        Str::limit((string) ($image['description'] ?? ''), 50),
    );
}
echo "   Vito OS -> image:\n";
foreach (config('core.operating_systems') as $os) {
    $imageId = Catalog::imageIdFor(OperatingSystem::from($os), $images);
    $name = collect($images)->firstWhere('imageId', $imageId)['name'] ?? 'NOT FOUND';
    printf("   %-10s %s %s\n", $os, $imageId ?? '-', $name);
}
echo "\n";

// 3. Regions: data center slugs compared with the static list the plugin offers.
$dataCenters = Http::withToken($client->token())
    ->withHeaders(['x-request-id' => (string) Str::uuid()])
    ->get(ContaboClient::API_URL.'/v1/data-centers', ['size' => 100])
    ->json('data') ?? [];
$slugs = collect($dataCenters)->pluck('regionName', 'regionSlug')->all();
echo "3. Region slugs from /v1/data-centers:\n";
foreach ($slugs as $slug => $name) {
    printf("   %-12s %-28s %s\n", $slug, $name, array_key_exists($slug, Catalog::regions()) ? 'offered' : 'NOT OFFERED by the plugin');
}
foreach (array_diff(array_keys(Catalog::regions()), array_keys($slugs)) as $missing) {
    printf("   %-12s %-28s %s\n", $missing, Catalog::regions()[$missing], 'offered by the plugin, NOT in /v1/data-centers');
}
echo "\n";

// 4. The body of an error response.
$error = Http::withToken($client->token())
    ->withHeaders(['x-request-id' => (string) Str::uuid()])
    ->get(ContaboClient::API_URL.'/v1/compute/instances/1');
echo "4. Error format (GET /v1/compute/instances/1): HTTP {$error->status()}\n   ".Str::limit($error->body(), 400)."\n\n";

// 5. Existing instances, useful for "Existing Contabo instance ID".
echo "5. Instances in the account:\n";
foreach ($client->instances(['size' => 100]) as $instance) {
    printf("   %-12s %-24s %-6s %-6s %-22s %s\n",
        $instance['instanceId'] ?? '?',
        $instance['displayName'] ?: ($instance['name'] ?? ''),
        $instance['productId'] ?? '',
        $instance['region'] ?? '',
        $instance['status'] ?? '',
        $instance['ipConfig']['v4']['ip'] ?? '',
    );
}

<?php

// Copied into Vito's tests/Feature by scripts/release-check.sh and removed afterwards.

use App\Actions\Plugins\BootPlugins;
use App\Actions\Plugins\DiscoverPlugins;
use App\Actions\Plugins\EnablePlugin;
use App\Actions\Plugins\Github\ExtractPlugin;
use App\Actions\Plugins\InstallPlugin;
use App\Models\Plugin;
use App\Models\PluginError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

test('the release archive installs, enables and boots like a GitHub plugin', function (): void {
    $zip = storage_path('app/release-check/contabo-provider-plugin.zip');
    $target = app_path('Vito/Plugins/Francescomalatesta/ContaboProviderPlugin');

    // The same steps as InstallGithubPlugin, after the download.
    if (class_exists(ZipArchive::class)) {
        app(ExtractPlugin::class)->handle($zip, $target);
    } else {
        // PHP without the zip extension: release-check.sh extracted the archive; move it the way ExtractPlugin does.
        $roots = File::directories(storage_path('app/release-check/extracted'));
        expect($roots)->toHaveCount(1);
        File::deleteDirectory($target);
        move_directory($roots[0], $target);
    }

    expect(File::exists($target.'/Plugin.php'))->toBeTrue()
        ->and(File::exists($target.'/README.md'))->toBeTrue()
        ->and(File::isDirectory($target.'/tests'))->toBeFalse()
        ->and(File::isDirectory($target.'/scripts'))->toBeFalse()
        ->and(File::isDirectory($target.'/docs'))->toBeFalse();

    app(DiscoverPlugins::class)->handle();
    $plugin = Plugin::query()->where('folder', 'Francescomalatesta/ContaboProviderPlugin')->firstOrFail();
    expect($plugin->namespace)->toBe('App\\Vito\\Plugins\\Francescomalatesta\\ContaboProviderPlugin\\Plugin');

    app(InstallPlugin::class)->handle($plugin->refresh());
    app(EnablePlugin::class)->handle($plugin->refresh());

    config(['server-provider.providers.contabo' => null]);
    app(BootPlugins::class)->handle();

    expect(PluginError::query()->count())->toBe(0)
        ->and($plugin->refresh()->is_enabled)->toBeTrue()
        ->and($plugin->name)->toBe('Contabo')
        ->and(config('server-provider.providers.contabo.label'))->toBe('Contabo');
});

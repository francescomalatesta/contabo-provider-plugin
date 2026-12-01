<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterServerProvider;
use App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Support\Catalog;

class Plugin extends AbstractPlugin
{
    /**
     * Seconds Vito waits for a new Contabo VPS to become reachable. Contabo usually activates a
     * VPS in one to three minutes, sometimes more; the SSH queue job must still have time left to
     * install the server's services after this.
     */
    public const PROVISION_TIMEOUT = 900;

    protected string $name = 'Contabo';

    protected string $description = 'Order, provision and cancel Contabo VPS from VitoDeploy.';

    public function boot(): void
    {
        RegisterServerProvider::make(Contabo::id())
            ->label('Contabo')
            ->handler(Contabo::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('contabo_credentials_help')
                        ->alert()
                        ->label('API credentials')
                        ->description('Find them in the Contabo Customer Control Panel, under API. The API user is your login email; the API password is the one you set on that page.')
                        ->link('Open the Contabo API page', 'https://my.contabo.com/api/details'),
                    DynamicField::make('client_id')
                        ->text()
                        ->half()
                        ->label('Client ID'),
                    DynamicField::make('client_secret')
                        ->password()
                        ->half()
                        ->label('Client Secret'),
                    DynamicField::make('api_user')
                        ->text()
                        ->half()
                        ->label('API User (email)'),
                    DynamicField::make('api_password')
                        ->password()
                        ->half()
                        ->label('API Password'),
                ])
            )
            ->createForm(
                DynamicForm::make([
                    DynamicField::make('contabo_contract_notice')
                        ->alert()
                        ->label('Contabo contracts')
                        ->description('A new VPS is a contract for the chosen period. Deleting the server from Vito powers it off and cancels the contract at the end of that period: Contabo does not end contracts early.'),
                    DynamicField::make('period')
                        ->select()
                        ->label('Contract period (months)')
                        ->options(Catalog::PERIODS)
                        ->default((string) Catalog::DEFAULT_PERIOD),
                    DynamicField::make('existing_instance_id')
                        ->text()
                        ->label('Existing Contabo instance ID (optional)')
                        ->placeholder('Leave empty to order a new VPS')
                        ->description('Reinstalls this instance with the selected operating system instead of ordering a new one. Everything on its disk is erased. Region, plan and contract period are those of the instance.'),
                ])
            )
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->provisionTimeout(self::PROVISION_TIMEOUT)
            ->register();
    }
}

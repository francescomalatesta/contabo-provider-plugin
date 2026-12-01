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
     * Seconds Vito waits for a new Contabo VPS to be ready. Contabo activates a VPS in a few
     * minutes, then its cloud-config runs a full dist-upgrade that can take more than ten; the
     * SSH queue job (3,630 s) must still have time left to install the server's services.
     */
    public const PROVISION_TIMEOUT = 1800;

    /** Contabo's public price list; the API has none. */
    public const PRICES_URL = 'https://contabo.com/en/vps/';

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
                        ->description('Client ID and Client Secret are in the Contabo Customer Control Panel, under Account › Security & Access. The API user is your login email. The API password is not your login password: set it with "Send Link" on the same page and follow the email Contabo sends. ')
                        ->link('Contabo guide', 'https://help.contabo.com/support/solutions/articles/103000270527-how-can-i-access-the-contabo-api-'),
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
                        // Vito renders the link right after the description, hence the trailing space.
                        ->description('A new VPS is a contract for the chosen period. Deleting the server from Vito powers it off and cancels the contract at the end of that period: Contabo does not end contracts early. ')
                        ->link('Check prices', self::PRICES_URL),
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

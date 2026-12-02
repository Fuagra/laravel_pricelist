<?php namespace Me\Pricelist;

use Backend;
use System\Classes\PluginBase;

/**
 * Plugin Information File
 *
 * @link https://docs.octobercms.com/4.x/extend/system/plugins.html
 */
class Plugin extends PluginBase
{
    /**
     * pluginDetails about this plugin.
     */
     public function pluginDetails()
    {
        return [
            'name'        => 'Pricelist',
            'description' => 'Импорт прайс-листа в Shopaholic',
            'author'      => 'Me',
            'icon'        => 'icon-leaf',
        ];
    }

    public function register()
	{
		$this->registerConsoleCommand('import:price', \Me\Pricelist\Console\ImportPrice::class);
	}

    /**
     * boot method, called right before the request route.
     */
    public function boot()
    {
        //
    }

    /**
     * registerComponents used by the frontend.
     */
    public function registerComponents()
    {
        return []; // Remove this line to activate

        return [
            'Me\Pricelist\Components\MyComponent' => 'myComponent',
        ];
    }

    /**
     * registerPermissions used by the backend.
     */
    public function registerPermissions()
    {
        return []; // Remove this line to activate

        return [
            'me.pricelist.some_permission' => [
                'tab' => 'Pricelist',
                'label' => 'Some permission'
            ],
        ];
    }

    /**
     * registerNavigation used by the backend.
     */
    public function registerNavigation()
    {
        return []; // Remove this line to activate

        return [
            'pricelist' => [
                'label' => 'Pricelist',
                'url' => Backend::url('me/pricelist/mycontroller'),
                'icon' => 'ph ph-leaf',
                'permissions' => ['me.pricelist.*'],
                'order' => 500,
            ],
        ];
    }
}

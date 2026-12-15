<?php

namespace BundlePackFlow\Providers;

use BundlePackFlow\Flow\PreparePackages;
use Plenty\Modules\Flow\Services\PluginFlowRegistrationService;
use Plenty\Plugin\ServiceProvider;

class BundlePackFlowServiceProvider extends ServiceProvider
{
    public function register()
    {
    }

    public function boot()
    {
        pluginApp(PluginFlowRegistrationService::class)->registerAction(pluginApp(PreparePackages::class));
    }
}

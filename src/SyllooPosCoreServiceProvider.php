<?php

namespace Rishadblack\SyllooPosCore;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Events\LocaleUpdated;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Rishadblack\SyllooAppBase\Config\RemoteConfig as BaseRemoteConfig;
use Rishadblack\SyllooAppBase\Contracts\DeviceStore;
use Rishadblack\SyllooAppBase\Contracts\MemberDirectory;
use Rishadblack\SyllooAppBase\Contracts\ReleaseSteps;
use Rishadblack\SyllooAppBase\Device\DeviceState as BaseDeviceState;
use Rishadblack\SyllooAppBase\Events\PersonSignedIn;
use Rishadblack\SyllooAppBase\Images\ImageCache as BaseImageCache;
use Rishadblack\SyllooAppBase\Pin\PinSignIn as BasePinSignIn;
use Rishadblack\SyllooAppBase\Release\DeviceRelease as BaseDeviceRelease;
use Rishadblack\SyllooAppBase\Update\AppUpdateService as BaseAppUpdateService;
use Rishadblack\SyllooPosCore\Contracts\CustomerDisplayScreen;
use Rishadblack\SyllooPosCore\Contracts\DrawerKick;
use Rishadblack\SyllooPosCore\Contracts\PrinterDiagnosis;
use Rishadblack\SyllooPosCore\Contracts\QueueWorkers;
use Rishadblack\SyllooPosCore\Contracts\ReceiptBarcode;
use Rishadblack\SyllooPosCore\Contracts\ReceiptPrinter;
use Rishadblack\SyllooPosCore\Contracts\TillSettings;
use Rishadblack\SyllooPosCore\Defaults\ArrayTillSettings;
use Rishadblack\SyllooPosCore\Defaults\Code128ReceiptBarcode;
use Rishadblack\SyllooPosCore\Defaults\NullCustomerDisplayScreen;
use Rishadblack\SyllooPosCore\Defaults\NullQueueWorkers;
use Rishadblack\SyllooPosCore\Defaults\NullReceiptPrinter;
use Rishadblack\SyllooPosCore\Defaults\WindowsPrinterDiagnosis;
use Rishadblack\SyllooPosCore\Defaults\WindowsRawDrawerKick;
use Rishadblack\SyllooPosCore\Http\FollowBusinessAddress;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\ProductPricing;
use Rishadblack\SyllooPosCore\Models\Unit;
use Rishadblack\SyllooPosCore\Models\Vat;
use Rishadblack\SyllooPosCore\Services\ApprovalLockout;
use Rishadblack\SyllooPosCore\Services\AppUpdateService;
use Rishadblack\SyllooPosCore\Services\CashierDirectory;
use Rishadblack\SyllooPosCore\Services\DeviceRelease;
use Rishadblack\SyllooPosCore\Services\ImageCache;
use Rishadblack\SyllooPosCore\Services\PinSignIn;
use Rishadblack\SyllooPosCore\Services\RemoteConfig;
use Rishadblack\SyllooPosCore\Services\TerminalReleaseSteps;
use Rishadblack\SyllooPosCore\Support\CartPriceCache;
use Rishadblack\SyllooPosCore\Support\SettingValues;
use Rishadblack\SyllooPosCore\Support\TerminalDeviceState;
use Rishadblack\SyllooPosCore\Support\TillNumbers;
use Rishadblack\SyllooPosCore\Support\TillTranslator;

/**
 * The shared core of the Sylloo POS tills: config `sylloo-pos-core`, the till's migrations, the receipt views
 * (`sylloo-pos-core::receipts.*`) and the texts (`device.*` and the till's words on the shared base's screens,
 * `sylloo-app-base::device.*`), in English and Bangla; the till's answers to the shared base that every till shares.
 *
 * Each till binds its own platform in its own service provider: the base's DeviceStore, Notifier and AppUpdater, and
 * this package's Contracts\TillSettings, Contracts\QueueWorkers, Contracts\ReceiptPrinter,
 * Contracts\CustomerDisplayScreen and Contracts\DrawerKick (and Contracts\ReceiptBarcode to draw its own); and it
 * registers Screens\TillScreens with its Contracts\TillScreenFace. Unbound, the defaults keep settings in memory,
 * print, show and start nothing, draw receipts' Code 128 and kick the drawer through the Windows print spooler.
 */
class SyllooPosCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sylloo-pos-core.php', 'sylloo-pos-core');

        $this->app->bindIf(TillSettings::class, ArrayTillSettings::class, true);
        $this->app->bindIf(QueueWorkers::class, NullQueueWorkers::class, true);
        $this->app->bindIf(ReceiptPrinter::class, NullReceiptPrinter::class, true);
        $this->app->bindIf(CustomerDisplayScreen::class, NullCustomerDisplayScreen::class, true);
        $this->app->bindIf(ReceiptBarcode::class, Code128ReceiptBarcode::class, true);
        $this->app->bindIf(DrawerKick::class, WindowsRawDrawerKick::class, true);
        $this->app->bindIf(PrinterDiagnosis::class, WindowsPrinterDiagnosis::class, true);

        $this->app->scoped(SettingValues::class);

        $this->answerTheSharedBase();

        $this->addTexts();

        // In Bangla the numbers put into texts are written in Bangla digits too (owner 2026-11-20).
        $this->app->extend('translator', fn (Translator $translator) => $translator::class === Translator::class ? TillTranslator::from($translator) : $translator);
    }

    /**
     * The till's answers to the shared base that are the same on every till: the terminal's device state (its extra
     * settings and the "almost ready" state), the cashiers as the people, the release steps "send sales first, then
     * wipe", and the till's classes over the base's (so the base's own calls get the till's class, and a test's mock
     * of it). Where they are kept (DeviceStore) and how they are shown is each till's.
     */
    protected function answerTheSharedBase(): void
    {
        $this->app->singleton(BaseDeviceState::class, fn (Application $app) => new TerminalDeviceState($app->make(DeviceStore::class)));
        $this->app->bind(MemberDirectory::class, CashierDirectory::class);
        $this->app->bind(ReleaseSteps::class, TerminalReleaseSteps::class);

        $this->app->singleton(RemoteConfig::class);
        $this->app->alias(RemoteConfig::class, BaseRemoteConfig::class);
        $this->app->bind(BaseImageCache::class, fn (Application $app) => $app->make(ImageCache::class));
        $this->app->bind(BaseAppUpdateService::class, fn (Application $app) => $app->make(AppUpdateService::class));
        $this->app->bind(BasePinSignIn::class, fn (Application $app) => $app->make(PinSignIn::class));
        $this->app->bind(BaseDeviceRelease::class, fn (Application $app) => $app->make(DeviceRelease::class));
    }

    public function boot(): void
    {
        $this->followBusinessAddress();

        // Lakh grouping for BDT or Bangla, western for other currencies, on both tills (owner 2026-11-20).
        TillNumbers::follow($this->app->getLocale());
        Event::listen(LocaleUpdated::class, fn (LocaleUpdated $updated) => TillNumbers::follow($updated->locale));

        // A manager who signs in here themself may approve again after wrong PINs on their name.
        Event::listen(PersonSignedIn::class, fn (PersonSignedIn $signedIn) => $this->app->make(ApprovalLockout::class)->signedIn($signedIn->member->memberKey()));

        // Whatever prices the cart changed here: the cart's kept prices are read again (audit M2).
        foreach ([Product::class, ProductPricing::class, Vat::class, Unit::class] as $pricing) {
            $pricing::saved(fn () => CartPriceCache::forget());
            $pricing::deleted(fn () => CartPriceCache::forget());
        }

        // The till settings kept for this request or job: read again after any write and at the start of a job.
        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => $this->app->make(SettingValues::class)->forgetAfter($query));
        Event::listen([TransactionRolledBack::class, JobProcessing::class], fn () => $this->app->make(SettingValues::class)->forget());

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'sylloo-pos-core');

        if (config('sylloo-pos-core.migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/sylloo-pos-core.php' => config_path('sylloo-pos-core.php')], 'sylloo-pos-core-config');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/sylloo-pos-core')], 'sylloo-pos-core-views');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'sylloo-pos-core-migrations');
        }
    }

    /**
     * Every ERP call follows the business's own address (activation at the portal, D8): on the HTTP client in use and
     * on any client a till binds later (a development till's local-certificate client), once per client.
     */
    protected function followBusinessAddress(): void
    {
        $follow = static function (HttpFactory $http): void {
            static $done = null;
            $done ??= new \WeakMap;

            if (! isset($done[$http])) {
                $done[$http] = true;
                $http->globalMiddleware(new FollowBusinessAddress);
            }
        };

        $this->app->afterResolving(HttpFactory::class, $follow);

        if ($this->app->resolved(HttpFactory::class)) {
            $follow($this->app->make(HttpFactory::class));
        }
    }

    /**
     * The texts are the till's own groups (`__('device.…')`, as before the move) and its words on the base's screens
     * (`resources/lang/vendor/sylloo-app-base`). The package's folder is read after Laravel's own and before the
     * app's `lang/`, so an app's file of the same name still wins.
     */
    protected function addTexts(): void
    {
        $path = __DIR__.'/../resources/lang';

        $this->app->extend('translation.loader', function (mixed $loader, Application $app) use ($path) {
            if (! $loader instanceof FileLoader || $loader::class !== FileLoader::class || $loader->namespaces() !== [] || $loader->jsonPaths() !== []) {
                if (is_object($loader) && method_exists($loader, 'addPath')) {
                    $loader->addPath($path);
                }

                return $loader;
            }

            $paths = $loader->paths();
            array_splice($paths, max(count($paths) - 1, 0), 0, [$path]);

            return new FileLoader($app['files'], $paths);
        });
    }
}

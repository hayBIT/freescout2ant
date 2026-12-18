<?php

namespace Modules\AmeiseModule\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Eloquent\Factory;
use Eventy;
use View;
use Config;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Modules\AmeiseModule\Console\Commands\ArchiveThreads;
use Modules\AmeiseModule\Console\Commands\CheckArchiveApi;
use Modules\AmeiseModule\Console\Commands\DisconnectAmeise;
use Modules\AmeiseModule\Console\Commands\ListArchiveEntries;
use Modules\AmeiseModule\Console\Commands\ResolveArchiveIds;
use Modules\AmeiseModule\Console\Commands\SeedArchiveEntries;
use Modules\AmeiseModule\Console\Commands\ProbeArchiveId;
defined('AMEISE_MODULE') || define('AMEISE_MODULE', 'ameisemodule');

class AmeiseModuleServiceProvider extends ServiceProvider
{
    /**
     * Indicates if loading of the provider is deferred.
     *
     * @var bool
     */
    protected $defer = false;

    /**
     * Boot the application events.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerConfig();
        $this->registerViews();
        $this->registerFactories();
        $this->commands([
            ArchiveThreads::class,
            CheckArchiveApi::class,
            ProbeArchiveId::class,
            DisconnectAmeise::class,
            ListArchiveEntries::class,
            ResolveArchiveIds::class,
            SeedArchiveEntries::class,
        ]);
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->hooks();
        $this->registerArchiveGuard();
        // Trigger the scheduling after the application has booted
        Event::listen('bootstrapped: Illuminate\Foundation\Bootstrap\BootProviders', function () {
            $this->schedule();
        });
    }

    /**
     * Module hooks.
     */
    public function hooks()
    {
        Eventy::addAction('conversation.action_buttons', function () {
            $tokenService = new \Modules\AmeiseModule\Services\TokenService('', auth()->user()->id);
            $url = $tokenService->getAuthUrl();
            echo View::make('ameise::partials/conversation_button', ['url' => $url])->render();
        }, 10, 2);

        // Stylesheet für das Ameise-Icon in der Einstellungs-Sidebar. Nur auf der
        // Einstellungsseite nötig, deshalb nicht global einbinden.
        Eventy::addAction('layout.head', function () {
            if (!\Helper::isRoute('settings')) {
                return;
            }
            echo '<link href="' . asset(\Modules\AmeiseModule\Services\Assets::url('css/settings.css'))
                . '" rel="stylesheet" type="text/css">';
        });

        // Übersetzungen für die Modul-Skripte. Priorität 5: Der Block muss vor
        // den Skripten stehen, die über layout.body_bottom eingebunden werden.
        Eventy::addAction('layout.body_bottom', function () {
            if (!auth()->user()) {
                return;
            }
            echo View::make('ameise::partials/lang_js')->render();
        }, 5);

        Eventy::addAction('layout.body_bottom', function () {
            echo View::make('ameise::partials/crm_modal')->render();
        }, 10, 2);

        Eventy::addAction('layout.body_bottom', function () {
            echo View::make('ameise::partials/crm_users')->render();
        }, 10, 2);

        Eventy::addAction('layout.body_bottom', function () {
            if (!auth()->user()) {
                return;
            }
            echo View::make('ameise::partials/archive_entry_modal')->render();
        }, 10, 2);

        // Sperre beim Schließen: Dialog für alle Seiten, auch die Liste, aus
        // der mehrere Konversationen auf einmal geschlossen werden.
        Eventy::addAction('layout.body_bottom', function () {
            $user = auth()->user();
            if (!$user
                || !\Modules\AmeiseModule\Services\ArchiveGuard::isEnabled()
                || !\Modules\AmeiseModule\Services\TokenService::isConnected($user->id)
            ) {
                return;
            }
            echo View::make('ameise::partials/archive_guard_modal')->render();
        }, 10, 2);
        // body_bottom steht vor jQuery; das Skript kommt deshalb in FreeScouts
        // Skriptliste, die nach jQuery und main.js geladen wird.
        Eventy::addFilter('javascripts', function ($javascripts) {
            $javascripts[] = \Module::getPublicPath(AMEISE_MODULE) . '/js/archive_guard.js';

            return $javascripts;
        });

        Eventy::addAction('conversation.created_by_user_can_undo', function ($conversation) {
            $this->archiveIfConnected($conversation);
        });
        Eventy::addAction('conversation.user_replied_can_undo', function ($conversation) {
            $this->archiveIfConnected($conversation);
        });
        Eventy::addAction('conversation.user_forwarded_can_undo', function ($conversation, $thread, $forwarded_conversation, $forwarded_thread) {
            $this->handleForwardedConversation($conversation, $forwarded_conversation, $forwarded_thread);
        }, 10, 4);
        Eventy::addAction('conversation.user_forwarded', function ($conversation, $thread, $forwarded_conversation, $forwarded_thread) {
            $this->handleForwardedConversation($conversation, $forwarded_conversation, $forwarded_thread);
        }, 10, 4);

        // Archivstatus in der Konversationsliste: einmal je Seite für alle
        // Zeilen laden, dann je Zeile nur noch aus dem Zwischenspeicher lesen.
        Eventy::addFilter('conversations_table.preload_table_data', function ($conversations) {
            \Modules\AmeiseModule\Services\ArchiveListStatus::preload($conversations);

            return $conversations;
        });
        Eventy::addAction('conversations_table.before_subject', function ($conversation) {
            $status = \Modules\AmeiseModule\Services\ArchiveListStatus::get($conversation);
            if ($status !== null) {
                echo trim(View::make('ameise::partials/list_status', ['status' => $status])->render());
            }
        });

        $this->registerSettings();
    }


    /**
     * Sperre beim Schließen (siehe Services/ArchiveGuard): FreeScout bietet
     * für Statuswechsel keinen Hook, der sie abbrechen könnte. Die Middleware
     * hängt deshalb an der Gruppe „web“ und prüft selbst, ob die Anfrage an
     * conversations.ajax geht.
     */
    private function registerArchiveGuard()
    {
        $router = $this->app['router'];
        if (method_exists($router, 'pushMiddlewareToGroup')) {
            $router->pushMiddlewareToGroup('web', \Modules\AmeiseModule\Http\Middleware\ArchiveGuardMiddleware::class);
        }
    }

    private function isUserConnected($user)
    {
        return $user && \Modules\AmeiseModule\Services\TokenService::isConnected($user->id);
    }

    private function createArchiver($userId)
    {
        $tokenService = new \Modules\AmeiseModule\Services\TokenService('', $userId);
        $apiClient = new \Modules\AmeiseModule\Services\CrmApiClient($tokenService);
        return new \Modules\AmeiseModule\Services\ConversationArchiver($apiClient);
    }

    private function archiveIfConnected($conversation)
    {
        $user = auth()->user();
        if (!$this->isUserConnected($user)) {
            return;
        }
        $this->createArchiver($user->id)->archiveConversationData($conversation);
    }

    private function handleForwardedConversation($conversation, $forwarded_conversation, $forwarded_thread)
    {
        $user = auth()->user();
        if (!$this->isUserConnected($user)) {
            return;
        }

        $archiver = $this->createArchiver($user->id);

        // Ausgeschlossene Absender werden weder archiviert noch zugeordnet.
        $excludedSender = $archiver->getExcludedSender($forwarded_conversation, $forwarded_thread);
        if ($excludedSender !== null) {
            $archiver->notifyExcludedSender($forwarded_conversation, $excludedSender);

            return;
        }

        $existingArchive = \Modules\AmeiseModule\Entities\CrmArchive::where('conversation_id', $conversation->id)
            ->where('archived_by', $user->id)
            ->first();
        if ($existingArchive) {
            \Modules\AmeiseModule\Entities\CrmArchive::create([
                'crm_user_id'    => $existingArchive->crm_user_id,
                'crm_user'       => $existingArchive->crm_user,
                'contracts'      => $existingArchive->contracts,
                'divisions'      => $existingArchive->divisions,
                'conversation_id'=> $forwarded_conversation->id,
                'archived_by'    => $user->id,
            ]);
        }

        $archiver->archiveConversationData($forwarded_conversation, $forwarded_thread, $user);
    }

    /**
     * Register settings.
     */
    private function registerSettings()
    {
        // Add item to settings sections.
        Eventy::addFilter('settings.sections', function ($sections) {
            // "ameise" ist kein Bootstrap-Glyphicon, sondern ein eigener Modifier:
            // FreeScout rendert daraus <i class="glyphicon glyphicon-ameise">, das
            // Modul zeichnet darin per settings.css das Ameisen-Icon.
            $sections['ameise'] = [ 'title' => __('Ameise'), 'icon' => 'ameise', 'order' => 200 ];

            return $sections;
        }, 15);

        // Section settings
        Eventy::addFilter('settings.section_settings', function ($settings, $section) {
            if ($section !== 'ameise') {
                return $settings;
            }

            $settings['ameise_client_secret'] = config('ameisemodule.ameise_client_secret');
            $settings['ameise_mode'] = config('ameisemodule.ameise_mode');
            $settings['ameise_client_id'] = config('ameisemodule.ameise_client_id');
            $settings['ameise_redirect_uri'] = route('crm.auth');
            $settings['ameise_archive_api_url'] = config('ameisemodule.ameise_archive_api_url');
            $settings['ameise_scope'] = config('ameisemodule.ameise_scope');
            $settings['ameise_max_attachment_mb'] = config('ameisemodule.ameise_max_attachment_mb');
            // Wird als Option in der Datenbank gespeichert (mehrzeilig, deshalb
            // kein .env-Eintrag).
            $settings['ameise_excluded_senders'] = \Modules\AmeiseModule\Services\SenderExclusion::getRawSetting();
            // Option in der Datenbank, Standard: an.
            $settings['ameise_customer_suggestion'] = \Modules\AmeiseModule\Services\CustomerSuggestion::isEnabled() ? 1 : 0;
            $settings['ameise_archive_guard'] = \Modules\AmeiseModule\Services\ArchiveGuard::isEnabled() ? 1 : 0;

            return $settings;
        }, 20, 2);

        // Section parameters.
        Eventy::addFilter('settings.section_params', function ($params, $section) {
            if ($section !== 'ameise') {
                return $params;
            }

            $params['settings'] = [
                'ameise_client_secret' => [
                    'env' => 'AMEISE_CLIENT_SECRET',
                ],
                'ameise_mode' => [
                    'env' => 'AMEISE_MODE',
                ],
                'ameise_client_id' => [
                    'env' => 'AMEISE_CLIENT_ID',
                ],
                'ameise_redirect_uri' => [
                    'env' => 'AMEISE_REDIRECT_URI',
                ],
                'ameise_archive_api_url' => [
                    'env' => 'AMEISE_ARCHIVE_API_URL',
                ],
                'ameise_scope' => [
                    'env' => 'AMEISE_SCOPE',
                ],
                'ameise_log_status' => [
                    'env' => 'AMEISE_LOG_STATUS',
                ],
                'ameise_max_attachment_mb' => [
                    'env' => 'AMEISE_MAX_ATTACHMENT_MB',
                ],
            ];

            return $params;
        }, 20, 2);

        // Settings view name
        Eventy::addFilter('settings.view', function ($view, $section) {
            if ($section !== 'ameise') {
                return $view;
            }

            return 'ameisemodule::settings';
        }, 20, 2);
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->registerTranslations();
    }

    /**
     * Register config.
     *
     * @return void
     */
    protected function registerConfig()
    {
        $this->publishes([
            __DIR__ . '/../Config/config.php' => config_path('ameisemodule.php'),
        ], 'config');
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/config.php',
            'ameisemodule'
        );
    }

    /**
     * Register views.
     *
     * @return void
     */
    public function registerViews()
    {
        $viewPath = resource_path('views/modules/ameisemodule');
        $sourcePath = __DIR__ . '/../Resources/views';

        $this->publishes([
            $sourcePath => $viewPath,
        ], 'views');

        $viewPaths = array_merge(array_map(function ($path) {
            return $path . '/modules/ameisemodule';
        }, \Config::get('view.paths')), [$sourcePath]);

        $this->loadViewsFrom($viewPaths, 'ameisemodule');
        $this->loadViewsFrom($viewPaths, 'ameise');
    }

    /**
     * Register translations.
     *
     * @return void
     */
    public function registerTranslations()
    {
        $this->loadJsonTranslationsFrom(__DIR__ . '/../Resources/lang');
    }

    /**
     * Register an additional directory of factories.
     * @source https://github.com/sebastiaanluca/laravel-resource-flow/blob/develop/src/Modules/ModuleServiceProvider.php#L66
     */
    public function registerFactories()
    {
        if (!app()->environment('production')) {
            app(Factory::class)->load(__DIR__ . '/../Database/factories');
        }
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [];
    }

    protected function schedule()
    {
        // Assuming you have access to the Schedule instance here
        // If not, you may need to resolve it from the container
        $schedule = app(Schedule::class);
        // Ein Lauf, der länger als fünf Minuten braucht, soll nicht vom nächsten
        // überholt werden und dieselben Threads erneut einreihen.
        $schedule->command('ameise:archive-threads')->everyFiveMinutes()->withoutOverlapping();
    }
}

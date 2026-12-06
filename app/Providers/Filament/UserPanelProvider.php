<?php

namespace App\Providers\Filament;

use App\Http\Middleware\RedirectAdminFromUserPanel;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Navigation\NavigationGroup;
use Filament\Http\Middleware\Authenticate as FilamentAuthenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Filament\Support\Assets\Js;
use Filament\Support\Assets\Css;

class UserPanelProvider extends PanelProvider
{
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
    
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('user')
            ->path('app')
            ->brandName('Gepinfo')
            ->login()
            ->sidebarCollapsibleOnDesktop()
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')

            // csak a Vezérlőpult marad a főoldalnak
            ->pages([
                \App\Filament\User\Pages\UserDashboard::class,
                \App\Filament\Pages\CapabilityMatrix::class,
            ])
            ->homeUrl(fn () => route('filament.user.pages.dashboard'))

            // csoportok: alapból zárva
            ->navigationGroups([
                NavigationGroup::make('Értékesítés')
                    ->icon('heroicon-o-receipt-percent')
                    ->collapsible()
                    ->collapsed(),
                NavigationGroup::make('Termelés')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->collapsible()
                    ->collapsed(),
                NavigationGroup::make('Készlet')
                    ->icon('heroicon-o-cube')
                    ->collapsible()
                    ->collapsed(),

                NavigationGroup::make('Dolgozók')
                    ->icon('heroicon-o-user-group')
                    ->collapsible()
                    ->collapsed(),

                NavigationGroup::make('Törzsadatok')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->collapsible()
                    ->collapsed(),
                
                NavigationGroup::make('Eszközök')          // ← Törzsadatok ALÁ kerül
                    ->icon('heroicon-o-clipboard-document-list')
                    ->collapsible()
                    ->collapsed(),
            ])

            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            // A UserDashboard a saját (csak ezt a panelt kiszolgáló) namespace-ében van, NEM a
            // fenti, admin panellel is megosztott app/Filament/Pages mappában -- enélkül a
            // közös mappa discoverPages()-e mindkét panelbe felvette volna a "dashboard" slug-ot
            // viselő osztályt, és a két Dashboard route egymást írta felül (ld. git history).
            ->discoverPages(in: app_path('Filament/User/Pages'), for: 'App\\Filament\\User\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')

            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                RedirectAdminFromUserPanel::class,
            ])
            ->authMiddleware([
                FilamentAuthenticate::class,
            ])

            // Opcionális: egyszerre csak 1 nyitott csoport
            ->renderHook('panels::body.end', fn () => view('filament.only-one-open-group'))
            ->assets([
                Css::make('fc-css', asset('vendor/fullcalendar/main.min.css')),
                Js::make('fc-js',   asset('vendor/fullcalendar/index.global.min.js')),

                // Saját Alpine komponens
                Js::make('time-entries-calendar', asset('js/time-entries-calendar.js')),
            ]);
    }
}

<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\FeedbackCenter;
use App\Filament\Pages\ManageStaffRoles;
use App\Filament\Pages\Settings;
use App\Filament\Resources\CustomerServiceResource;
use App\Filament\Resources\UserResource;
use App\Http\Middleware\StaffLocale;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

use function Filament\Support\original_request;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->defaultThemeMode(ThemeMode::Light)
            ->darkMode(false)
            ->sidebarWidth('18rem')
            ->sidebarCollapsibleOnDesktop()
            ->collapsedSidebarWidth('4.5rem')
            ->maxContentWidth(Width::Full)
            ->homeUrl(fn () => FeedbackCenter::getUrl())
            ->userMenu(false)
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder
                ->items([
                    ...array_map(
                        fn (NavigationItem $item): NavigationItem => $item->activeWhen(fn (): bool => ! original_request()->routeIs(
                            UserResource::getRouteBaseName().'.*',
                            CustomerServiceResource::getRouteBaseName().'.*',
                            Settings::getRouteName(),
                            ManageStaffRoles::getRouteName(),
                            ...(Dashboard::canAccess() ? Dashboard::getNavigationItemActiveRoutePattern() : []),
                        )),
                        FeedbackCenter::getNavigationItems(),
                    ),
                ])
                ->groups([
                    NavigationGroup::make()->label(fn () => __('feedback.nav_administration'))->collapsible(false)->items([
                        ...(Settings::canAccess() ? array_map(
                            fn (NavigationItem $item): NavigationItem => $item->activeWhen(fn (): bool => original_request()->routeIs(
                                Settings::getRouteName(), CustomerServiceResource::getRouteBaseName().'.*',
                            )),
                            Settings::getNavigationItems(),
                        ) : []),
                        ...(UserResource::canViewAny() ? array_map(
                            fn (NavigationItem $item): NavigationItem => $item->activeWhen(fn (): bool => original_request()->routeIs(
                                UserResource::getRouteBaseName().'.*', ManageStaffRoles::getRouteName(),
                            )),
                            UserResource::getNavigationItems(),
                        ) : []),
                    ]),
                ]))
            ->brandName('Easygold Marketing')
            ->brandLogo(fn () => view('filament.partials.brand'))
            ->brandLogoHeight('5rem')
            ->favicon(asset('images/easygold-marketing-mark.svg'))
            ->renderHook('panels::head.end', fn () => view('filament.partials.theme'))
            ->renderHook('panels::sidebar.logo.after', fn () => view('filament.partials.sidebar-mark'))
            ->renderHook('panels::sidebar.nav.start', fn () => view('filament.partials.sidebar-toggle'))
            ->renderHook('panels::topbar.end', fn () => view('filament.partials.account-bar'))
            ->colors([
                'primary' => Color::hex('#073A4B'),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->font('Noto Sans Lao')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([

            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([StaffLocale::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

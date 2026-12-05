<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\VisitorDeviceBreakdown;
use App\Filament\Widgets\VisitorHourlyChart;
use App\Filament\Widgets\VisitorReferrerBreakdown;
use App\Filament\Widgets\VisitorStatsOverview;
use App\Filament\Widgets\VisitorTrendChart;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

class WebsiteAnalytics extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationGroup = 'Kimutatások';
    protected static ?string $navigationLabel = 'Honlap látogatottság';
    protected static ?string $title = 'Honlap látogatottság';
    protected static string $view = 'filament.pages.website-analytics';

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) Auth::user()?->hasRole('admin');
    }

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasRole('admin');
    }

    protected function getHeaderWidgets(): array
    {
        return [
            VisitorStatsOverview::class,
            VisitorTrendChart::class,
            VisitorHourlyChart::class,
            VisitorDeviceBreakdown::class,
            VisitorReferrerBreakdown::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int | string | array
    {
        return 2;
    }
}

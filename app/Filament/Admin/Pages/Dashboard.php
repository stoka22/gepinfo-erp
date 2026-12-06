<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Widgets\VisitorDeviceBreakdown;
use App\Filament\Widgets\VisitorHourlyChart;
use App\Filament\Widgets\VisitorReferrerBreakdown;
use App\Filament\Widgets\VisitorStatsOverview;
use App\Filament\Widgets\VisitorTrendChart;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * A vezérlőpulton csak az ERP-hez kapcsolódó widgetek maradjanak -- a honlap-látogatottság
 * widgetei a saját, külön "Honlap látogatottság" oldalra kerültek (ld. WebsiteAnalytics).
 */
class Dashboard extends BaseDashboard
{
    public function getWidgets(): array
    {
        return array_diff(parent::getWidgets(), [
            VisitorStatsOverview::class,
            VisitorTrendChart::class,
            VisitorDeviceBreakdown::class,
            VisitorReferrerBreakdown::class,
            VisitorHourlyChart::class,
        ]);
    }
}

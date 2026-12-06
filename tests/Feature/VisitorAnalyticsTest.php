<?php

use App\Filament\Admin\Pages\Dashboard as AdminDashboard;
use App\Filament\Pages\WebsiteAnalytics;
use App\Filament\Widgets\VisitorDeviceBreakdown;
use App\Filament\Widgets\VisitorHourlyChart;
use App\Filament\Widgets\VisitorReferrerBreakdown;
use App\Filament\Widgets\VisitorStatsOverview;
use App\Filament\Widgets\VisitorTrendChart;

it('classifies devices from the user agent string', function () {
    expect(VisitorDeviceBreakdown::deviceTypeFor('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36'))->toBe('Desktop');
    expect(VisitorDeviceBreakdown::deviceTypeFor('Mozilla/5.0 (Linux; Android 14; Pixel 8) Mobile Safari/537.36'))->toBe('Mobil');
    expect(VisitorDeviceBreakdown::deviceTypeFor('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)'))->toBe('Mobil');
    expect(VisitorDeviceBreakdown::deviceTypeFor('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X)'))->toBe('Tablet');
});

it('resolves the referrer source, bucketing blank as Direkt and own-site referrers as internal navigation (null)', function () {
    config(['app.url' => 'https://gepinfo.hu']);

    expect(VisitorReferrerBreakdown::sourceFor(null))->toBe('Direkt');
    expect(VisitorReferrerBreakdown::sourceFor(''))->toBe('Direkt');
    expect(VisitorReferrerBreakdown::sourceFor('https://www.google.com/search?q=gepinfo'))->toBe('www.google.com');
    expect(VisitorReferrerBreakdown::sourceFor('https://gepinfo.hu/szolgaltatasok'))->toBeNull();
});

it('formats a conversion rate, guarding against division by zero', function () {
    expect(VisitorStatsOverview::formatRate(3, 10))->toBe('30,0%');
    expect(VisitorStatsOverview::formatRate(0, 0))->toBe('—');
});

it('keeps the visitor-analytics widgets off the main ERP dashboard, and only on the Website Analytics page', function () {
    $visitorWidgets = [
        VisitorStatsOverview::class,
        VisitorTrendChart::class,
        VisitorHourlyChart::class,
        VisitorDeviceBreakdown::class,
        VisitorReferrerBreakdown::class,
    ];

    $dashboardWidgets = (new AdminDashboard())->getWidgets();
    foreach ($visitorWidgets as $widget) {
        expect($dashboardWidgets)->not->toContain($widget);
    }

    $method = new ReflectionMethod(WebsiteAnalytics::class, 'getHeaderWidgets');
    $method->setAccessible(true);
    expect($method->invoke(new WebsiteAnalytics()))->toEqual($visitorWidgets);
});

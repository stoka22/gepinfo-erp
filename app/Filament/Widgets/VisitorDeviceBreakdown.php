<?php

namespace App\Filament\Widgets;

use App\Models\PageVisit;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;

class VisitorDeviceBreakdown extends ChartWidget
{
    protected static ?string $heading = 'Eszköztípus (elmúlt 30 nap)';

    protected static ?int $sort = -8;

    public static function canView(): bool
    {
        return (bool) Auth::user()?->hasRole('admin');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /** User-Agent string alapú durva becslés: Tablet / Mobil / Desktop. Nincs külön UA-parser csomag, nem is kell -- ez a 3 kategória elég a kimutatáshoz. */
    public static function deviceTypeFor(string $userAgent): string
    {
        if (stripos($userAgent, 'ipad') !== false || stripos($userAgent, 'tablet') !== false) {
            return 'Tablet';
        }

        if (stripos($userAgent, 'mobile') !== false || stripos($userAgent, 'android') !== false || stripos($userAgent, 'iphone') !== false) {
            return 'Mobil';
        }

        return 'Desktop';
    }

    protected function getData(): array
    {
        $counts = ['Desktop' => 0, 'Mobil' => 0, 'Tablet' => 0];

        PageVisit::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->whereNotNull('user_agent')
            ->pluck('user_agent')
            ->each(function (string $userAgent) use (&$counts) {
                $counts[self::deviceTypeFor($userAgent)]++;
            });

        return [
            'datasets' => [[
                'data' => array_values($counts),
                'backgroundColor' => ['#2563eb', '#16a34a', '#d97706'],
            ]],
            'labels' => array_keys($counts),
        ];
    }
}

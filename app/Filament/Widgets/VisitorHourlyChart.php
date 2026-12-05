<?php

namespace App\Filament\Widgets;

use App\Models\PageVisit;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class VisitorHourlyChart extends ChartWidget
{
    protected static ?string $heading = 'Napszak szerinti forgalom (elmúlt 30 nap)';

    protected static ?int $sort = -6;

    public static function canView(): bool
    {
        return (bool) Auth::user()?->hasRole('admin');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $counts = PageVisit::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->select(DB::raw('HOUR(created_at) as hour'), DB::raw('count(*) as total'))
            ->groupBy('hour')
            ->pluck('total', 'hour');

        $hours = collect(range(0, 23));

        return [
            'datasets' => [[
                'label' => 'Látogatások',
                'data' => $hours->map(fn (int $hour) => (int) ($counts[$hour] ?? 0))->all(),
                'backgroundColor' => '#2563eb',
            ]],
            'labels' => $hours->map(fn (int $hour) => sprintf('%02d', $hour))->all(),
        ];
    }
}

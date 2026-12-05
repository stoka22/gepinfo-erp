<?php

namespace App\Filament\Widgets;

use App\Models\PageVisit;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Auth;

class VisitorReferrerBreakdown extends ChartWidget
{
    protected static ?string $heading = 'Honnan jönnek a látogatók (elmúlt 30 nap)';

    protected static ?int $sort = -7;

    public static function canView(): bool
    {
        return (bool) Auth::user()?->hasRole('admin');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * A referrer URL host-ja, "Direkt"-re esve ha nincs referrer, és NULL-ra esve (kiszűrve)
     * ha a saját honlapra mutat -- azok nem külső forgalmat, hanem belső navigációt jeleznek.
     */
    public static function sourceFor(?string $referrer): ?string
    {
        if (blank($referrer)) {
            return 'Direkt';
        }

        $host = parse_url($referrer, PHP_URL_HOST);

        if (! $host) {
            return 'Direkt';
        }

        $ownHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($ownHost && $host === $ownHost) {
            return null; // belső navigáció, nem forgalomforrás
        }

        return $host;
    }

    protected function getData(): array
    {
        $counts = PageVisit::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->pluck('referrer')
            ->map(fn (?string $referrer) => self::sourceFor($referrer))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(8);

        return [
            'datasets' => [[
                'label' => 'Látogatások',
                'data' => $counts->values()->all(),
                'backgroundColor' => '#2563eb',
            ]],
            'labels' => $counts->keys()->all(),
        ];
    }
}

<?php

namespace App\Filament\Widgets;

use App\Application\Analytics;
use App\Application\ReportFilters;
use Carbon\CarbonImmutable;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Js;

class Trend extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?bool $isLazyLoaded = false;

    protected ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return auth()->user()?->can('analytics.read') ?? false;
    }

    public function getHeading(): string
    {
        return __('feedback.average_over_time');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $m = app(Analytics::class)->summary(auth()->user(), $this->pageFilters ?? []);
        $rows = $m['trend'];

        $points = [];
        $previous = null;
        $filters = ReportFilters::dateRange($this->pageFilters ?? []);
        if ($rows) {
            $points[] = ['x' => CarbonImmutable::parse($filters['from'] ?? $rows[0]['date'], 'Asia/Vientiane')->startOfDay()->getTimestampMs(), 'y' => null];
        }
        foreach ($rows as $row) {
            $day = CarbonImmutable::parse($row['date'], 'Asia/Vientiane')->addHours(12);
            if ($previous && $previous->diffInDays($day) > 1) {
                $points[] = ['x' => $previous->addDay()->getTimestampMs(), 'y' => null];
            }
            $points[] = ['x' => $day->getTimestampMs(), 'y' => $row['average']];
            $previous = $day;
        }
        if ($rows) {
            $points[] = ['x' => CarbonImmutable::parse($filters['until'] ?? $rows[array_key_last($rows)]['date'], 'Asia/Vientiane')->endOfDay()->getTimestampMs(), 'y' => null];
        }

        return ['labels' => array_column($rows, 'date'), 'datasets' => [[
            'label' => __('feedback.average_stars'), 'data' => $points,
            'borderColor' => '#1689f8', 'backgroundColor' => '#1689f8',
            'pointBackgroundColor' => '#1689f8', 'pointBorderColor' => '#d9ecff',
            'pointBorderWidth' => 5, 'pointRadius' => 6, 'pointHoverRadius' => 8,
            'borderWidth' => 2, 'fill' => false, 'spanGaps' => false, 'tension' => 0.15, 'clip' => false,
        ]]];
    }

    protected function getOptions(): RawJs
    {
        $locale = app()->getLocale() === 'lo' ? 'lo-LA' : 'en-GB';
        $label = Js::from(__('feedback.average_stars'))->toHtml();

        return RawJs::make(<<<JS
        {
            maintainAspectRatio: false,
            layout: { padding: { top: 10, right: 12, bottom: 4 } },
            scales: {
                x: { type: 'linear', bounds: 'data', grid: { display: false },
                    afterBuildTicks: function(scale) {
                        const day = 86400000;
                        const noon = 43200000 - 25200000;
                        const first = Math.ceil((scale.min - noon) / day) * day + noon;
                        const count = Math.floor((scale.max - first) / day) + 1;
                        const limit = scale.chart.width < 480 ? 4 : 6;
                        const step = Math.max(1, Math.ceil(count / limit));
                        scale.ticks = [];
                        for (let index = 0; index < count; index += step) {
                            scale.ticks.push({ value: first + index * day });
                        }
                    }, ticks: {
                    maxTicksLimit: 6, maxRotation: 0,
                    callback: function(value) { return new Intl.DateTimeFormat('$locale', { day: '2-digit', month: 'short', timeZone: 'Asia/Vientiane' }).format(new Date(value)); }
                } },
                y: { min: 0, max: 5, ticks: { stepSize: 1 }, grid: { color: '#e5eaf0' }, border: { display: false, dash: [4, 4] }, title: { display: true, text: $label } }
            },
            plugins: { legend: { display: false }, tooltip: { callbacks: {
                title: function(items) { return new Intl.DateTimeFormat('$locale', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'Asia/Vientiane' }).format(new Date(items[0].parsed.x)); },
                label: function(item) { return $label + ': ' + item.parsed.y.toFixed(2) + ' / 5'; }
            } } }
        }
        JS);
    }

    public function getEmptyStateHeading(): string
    {
        return __('feedback.no_data');
    }

    public function getEmptyStateDescription(): ?string
    {
        return __('feedback.question_hint');
    }

    public function isEmpty(): bool
    {
        return empty($this->getCachedData()['labels']);
    }
}

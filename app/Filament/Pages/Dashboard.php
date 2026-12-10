<?php

namespace App\Filament\Pages;

use App\Application\Access;
use App\Application\Analytics;
use App\Application\Exports;
use App\Application\ReportFilters;
use App\Application\UserServiceCustomerTotal;
use App\Filament\Support\FilterFields;
use App\Filament\Widgets\Trend;
use App\Models\Question;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Dashboard extends \Filament\Pages\Dashboard
{
    use HasFiltersForm {
        getFiltersSessionKey as private baseFiltersSessionKey;
    }

    protected string $view = 'filament.pages.dashboard';

    public function summary(): array
    {
        return app(Analytics::class)->summary(auth()->user(), $this->dataFilters());
    }

    public function respondentGenders(): array
    {
        return app(Analytics::class)->respondentGenders(auth()->user(), $this->dataFilters());
    }

    public function customerTotal(): array
    {
        $total = app(UserServiceCustomerTotal::class)->read(auth()->user());
        $answered = ReportFilters::query(['exclude_demo' => true])
            ->where('actor_user_id', '!=', '')->distinct()->count('actor_user_id');

        return $total + [
            'answered' => $answered,
            'unanswered' => $total['total'] !== null && $answered <= $total['total']
                ? $total['total'] - $answered : null,
        ];
    }

    public function choiceSummary(): array
    {
        $filters = $this->dataFilters();
        $analytics = app(Analytics::class);
        $responses = ReportFilters::query($filters);
        $question = isset($filters['question_id']) ? Question::where('type', 'choice')->find($filters['question_id']) : null;
        $question ??= $analytics->latestAnsweredQuestion($responses, 'choice');

        if (! $question) {
            return [];
        }

        $filters['question_id'] = $question->id;
        unset($filters['rating']);

        return [
            'question' => $question->label[app()->getLocale()] ?? $question->label['en'],
            'options' => $analytics->summary(auth()->user(), $filters, $responses->select('id'))['choices'],
        ];
    }

    public function recentFeedback(): Collection
    {
        if (! auth()->user()->can('feedback.read')) {
            return collect();
        }

        return ReportFilters::query($this->dataFilters())
            ->whereHas('answers', fn ($query) => $query->whereNotNull('text_value')->where('text_value', '!=', ''))
            ->with('answers.question')->latest('received_at')->limit(3)->get();
    }

    public function dataFilters(): array
    {
        return ['exclude_demo' => true, 'default_rating_question' => true] + array_diff_key($this->filters ?? [], array_flip(['source', 'actor_user_id', 'app_version', 'os']));
    }

    #[Unexposed]
    public function getFiltersSessionKey(): string
    {
        return $this->baseFiltersSessionKey().'.all-responses';
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('analytics.read') ?? false;
    }

    public function getTitle(): string
    {
        return __('feedback.dashboard');
    }

    public function getHeading(): ?string
    {
        return null;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('feedback.nav_overview');
    }

    public static function getNavigationLabel(): string
    {
        return __('feedback.dashboard');
    }

    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [
            static::getRouteName(),
        ];
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function filtersForm(Schema $schema): Schema
    {
        $fields = FilterFields::make();

        foreach (array_slice($fields, 0, 2) as $dateField) {
            $dateField->extraFieldWrapperAttributes(['class' => 'eg-dashboard-date-field'])
                ->extraInputAttributes(['class' => 'eg-dashboard-date-input']);
        }

        return $schema->columns(['default' => 1, 'md' => 2, 'xl' => 3])->components([
            $fields[0]->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                if ($state && $get('until') && $state > $get('until')) {
                    $set('until', $state);
                }
            }),
            $fields[1]->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                if ($state && $get('from') && $state < $get('from')) {
                    $set('from', $state);
                }
            }),
            Actions::make($this->dashboardExportActions())->extraAttributes(['class' => 'eg-dashboard-export-actions', 'data-dashboard-export-exclude' => '']),
            Grid::make(['default' => 1, 'md' => 2, 'xl' => 5])
                ->schema([
                    $fields[2], $fields[3], $fields[4]->helperText(null), $fields[7],
                    Select::make('transaction_type')->label(__('feedback.transaction_type'))
                        ->placeholder(__('feedback.filter_all'))->options(__('feedback.rules_transaction_names')),
                ])->columnSpanFull(),
        ]);
    }

    protected function dashboardExportActions(): array
    {
        return [Action::make('exportPng')->label(__('feedback.export_dashboard_png'))->icon('heroicon-o-photo')
            ->visible(fn () => auth()->user()->can('report.export') && auth()->user()->can('feedback.read'))
            ->extraAttributes(['data-dashboard-export-button' => '',
                'data-export-working' => __('feedback.export_dashboard_working'),
                'data-export-error' => __('feedback.export_dashboard_error'),
                'data-export-success' => __('feedback.export_dashboard_success'),
            ])->action(function (): void {
                Access::check(auth()->user(), 'analytics.read');
                Access::check(auth()->user(), 'report.export');
                Access::check(auth()->user(), 'feedback.read');
                $this->dispatch('dashboard-export-png');
            }), Action::make('exportPdf')->label('Export PDF')->outlined()->visible(fn () => auth()->user()->can('report.export') && auth()->user()->can('feedback.read'))->action(function (): StreamedResponse {
                $exports = app(Exports::class);
                $job = $exports->create(auth()->user(), $this->dataFilters(), 'pdf');

                return $exports->download(auth()->user(), $job);
            })];
    }

    public function getWidgets(): array
    {
        return [Trend::class];
    }
}

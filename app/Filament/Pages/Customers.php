<?php

namespace App\Filament\Pages;

use App\Application\Access;
use App\Application\CustomerRosterExport;
use App\Application\Customers as CustomerService;
use App\Application\ReportFilters;
use App\Filament\Support\FilterFields;
use App\Models\CohortMember;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Customers extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.customers';

    protected static ?int $navigationSort = 3;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    public ?array $filters = [];

    public string $customerSource = 'complete';

    public function mount(): void
    {
        $source = request()->query('customer_source', 'complete');
        abort_unless(is_string($source) && in_array($source, ['complete', 'latest_import'], true), 422);
        $this->customerSource = $source;
        $input = request()->query('filters');
        abort_unless($input === null || is_array($input), 422);
        $this->filters = $input === null ? collect(ReportFilters::defaults())->except(['survey_version_id', 'question_id'])->all() : ReportFilters::validate($input);
        $this->filtersForm->fill($this->filters);
    }

    public function updatedFilters(): void
    {
        $this->resetValidation();
        $this->resetPage();
    }

    public function updatedCustomerSource(): void
    {
        Access::check(auth()->user(), 'customers.read');
        abort_unless(in_array($this->customerSource, ['complete', 'latest_import'], true), 422);
        $this->resetPage();
    }

    private function customerQuery(): Builder
    {
        try {
            $query = app(CustomerService::class)->transactions(auth()->user(), $this->currentFilters(), $this->customerSource);

            return $this instanceof FeedbackReports && filled($this->nameSearch)
                ? ReportFilters::searchName($query, $this->nameSearch, 'display_name', 'cohort_members.id')
                : $query;
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $field => $messages) {
                $this->addError('filters.'.$field, $messages[0]);
            }

            return app(CustomerService::class)->transactions(auth()->user(), [])->whereRaw('1=0');
        }
    }

    private function currentFilters(): array
    {
        return array_replace($this->filters ?? [], ['source' => 'auto_prompt']);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('customers.read') ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('feedback.nav_overview');
    }

    public static function getNavigationLabel(): string
    {
        return __('feedback.customers');
    }

    public function getTitle(): string
    {
        return __('feedback.customers');
    }

    public function getHeading(): ?string
    {
        return null;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components(FilterFields::customerList())->statePath('filters')->columns(['default' => 1, 'md' => 2, 'xl' => 5])->live();
    }

    public function searchCustomers(): void
    {
        Access::check(auth()->user(), 'customers.read');
        $this->filtersForm->getState();
        $this->resetPage();
    }

    public function exportRoster(string $format): StreamedResponse
    {
        Access::check(auth()->user(), 'customers.read');
        Access::check(auth()->user(), 'report.export');
        $this->filtersForm->getState();

        return app(CustomerRosterExport::class)->download(auth()->user(), $this->getFilteredSortedTableQuery(), $format, $this->customerSource,
            array_keys($this->getTable()->getVisibleColumns()));
    }

    public function table(Table $table): Table
    {
        return $table->query(fn (): Builder => $this->customerQuery())->columns([
            TextColumn::make('number')->label('#')->rowIndex(),
            TextColumn::make('phone')->label(__('feedback.customer'))->default('—')
                ->description(function (CohortMember $record): ?string {
                    if ($record->cohort_snapshot_id === null && ! filled($record->display_name) && ! filled($record->phone)) {
                        return __('feedback.customer_profile_pending');
                    }

                    return $this instanceof FeedbackReports ? null : ($record->app_reported_phone && filled($record->phone) ? __('feedback.customer_app_reported') : null);
                })
                ->visible(fn (): bool => auth()->user()->can('customer_identity.read')),
            TextColumn::make('actor_user_id')->label(__('feedback.customer_user_id'))
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('display_name')->label(__('feedback.name'))->placeholder('—')
                ->visible(fn (): bool => auth()->user()->can('customer_identity.read')),
            TextColumn::make('contact_phone')->label(__('feedback.customer_phone'))->state(fn (CohortMember $record): ?string => $record->phone)->placeholder('—')
                ->visible(fn (): bool => ! ($this instanceof FeedbackReports) && auth()->user()->can('customer_identity.read')),
            TextColumn::make('transaction_type')->label(__('feedback.transaction_type'))
                ->state(fn (CohortMember $record): ?string => ($type = $record->latestFilteredResponse?->context?->transaction_type)
                    ? __('feedback.rules_transaction_names')[$type] ?? $type : null)
                ->alignCenter()
                ->extraHeaderAttributes(['class' => 'eg-customer-transaction-header'])
                ->extraCellAttributes(['class' => 'eg-customer-transaction-cell'])
                ->wrap()->placeholder('—')->visible(fn (): bool => auth()->user()->can('feedback.read')),
            TextColumn::make('invitation_status')->label(__('feedback.invitation_status'))
                ->state(fn (CohortMember $record): string => __('feedback.'.(! $record->identity_complete ? 'unknown'
                    : ($record->shown_count ? 'shown' : ($record->invitation_count ? 'eligible' : 'not_invited')))))->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('latest_at')->label(__('feedback.customer_latest_response'))->dateTime('d/m/Y H:i', timezone: 'Asia/Vientiane')->placeholder('—'),
            TextColumn::make('latestFilteredResponse.version.survey.name')->label(__('feedback.survey'))->wrap()->placeholder('—')->visible(fn (): bool => auth()->user()->can('feedback.read')),
            ViewColumn::make('question')->label(__('feedback.question'))->view('filament.partials.customer-answer-values', ['answerField' => 'question'])->visible(fn (): bool => auth()->user()->can('feedback.read')),
            ViewColumn::make('rating')->label(__('feedback.rating'))->view('filament.partials.customer-answer-values', ['answerField' => 'rating'])->visible(fn (): bool => auth()->user()->can('feedback.read')),
            ViewColumn::make('selected_answers')->label(__('feedback.customer_selected_answers'))->view('filament.partials.customer-answer-values', ['answerField' => 'selected_answers'])->visible(fn (): bool => auth()->user()->can('feedback.read')),
            ViewColumn::make('feedback_text')->label(__('feedback.customer_additional_feedback'))->view('filament.partials.customer-answer-values', ['answerField' => 'feedback_text'])->visible(fn (): bool => auth()->user()->can('feedback.read')),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('cohort_members.latest_at')->orderByDesc('cohort_members.id'))->paginated([10, 25, 50])->columnManager(false)
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search): Builder => ReportFilters::searchPhone($query, $search, 'phone', 'cohort_members.id'))
            ->searchPlaceholder(__('feedback.customer_search_phone'))
            ->recordActions([Action::make('history')->label(__('feedback.details'))->icon('heroicon-m-ellipsis-vertical')->color('gray')
                ->authorize(fn (): bool => auth()->user()?->can('feedback.read') ?? false)
                ->url(fn (CohortMember $record): string => CustomerDetail::getUrl(['record' => $record->id, 'response_id' => $record->latest_response_id,
                    'filters' => ReportFilters::validate($this->currentFilters()), 'customer_source' => $this->customerSource])),
            ])->emptyStateHeading(__('feedback.empty'));
    }
}

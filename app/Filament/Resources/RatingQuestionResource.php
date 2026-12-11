<?php

namespace App\Filament\Resources;

use App\Application\Access;
use App\Application\ReportFilters;
use App\Filament\Support\FilterFields;
use App\Filament\Support\SurveyFields;
use App\Models\SurveyVersion;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\FiltersResetActionPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RatingQuestionResource extends SurveyResource
{
    protected static ?string $navigationLabel = 'rating_questions';

    protected static ?string $slug = 'rating-questions';

    protected static ?int $navigationSort = 3;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-s-star';

    protected static function previewSource(): string
    {
        return 'auto_prompt';
    }

    protected static function fields(): array
    {
        return SurveyFields::make(ratingMode: true);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('questions', fn (Builder $query) => $query->where('type', 'rating'))
            ->addSelect(['latest_published_version_id' => SurveyVersion::query()->select('id')
                ->whereColumn('survey_id', 'survey_versions.survey_id')->where('status', 'published')
                ->orderByDesc('version')->limit(1)])
            ->with('questions.options', 'survey');
    }

    private static function isReadyForUse(SurveyVersion $record): bool
    {
        return $record->status === 'published'
            && (string) $record->id === (string) $record->latest_published_version_id
            && $record->questions->contains(fn ($question): bool => $question->type === 'rating' && $question->enabled);
    }

    private static function canShowQuestionActions(SurveyVersion $record): bool
    {
        return ! (in_array($record->status, ['approved', 'published'], true) && ! self::isReadyForUse($record));
    }

    public static function table(Table $table): Table
    {
        $columns = [
            TextColumn::make('number')->label('#')->rowIndex(),
            TextColumn::make('survey.name')->label(__('feedback.survey'))->searchable()
                ->extraHeaderAttributes(['class' => 'eg-rating-survey-column'])->extraCellAttributes(['class' => 'eg-rating-survey-column'])->wrap(),
            TextColumn::make('rating_questions')->label(__('feedback.question'))->state(fn ($record) => $record->questions->where('type', 'rating')->map(fn ($question) => $question->label[app()->getLocale()] ?? $question->label['en'])->all())->listWithLineBreaks()->wrap()
                ->extraHeaderAttributes(['class' => 'eg-rating-question-column'])->extraCellAttributes(['class' => 'eg-rating-question-column']),
        ];
        foreach (range(5, 1) as $rating) {
            $columns[] = TextColumn::make('reasons_'.$rating)->label(__('feedback.stars_count', ['count' => $rating]))
                ->state(fn ($record) => $record->questions->where('type', 'rating')->flatMap(fn ($question) => $question->options->where('rating_value', $rating)->map(fn ($option) => $option->label[app()->getLocale()] ?? $option->label['en']))->all())
                ->listWithLineBreaks()->bulleted()->wrap()->alignStart()->placeholder('—')
                ->extraHeaderAttributes(['class' => 'eg-rating-reasons-column'])->extraCellAttributes(['class' => 'eg-rating-reasons-column']);
        }
        $columns[] = TextColumn::make('version')->label(__('feedback.version'))->sortable();
        $columns[] = TextColumn::make('status')->label(__('feedback.status'))
            ->formatStateUsing(fn (string $state): string => __('feedback.rating_version_states.'.$state))->badge()
            ->color(fn (string $state): string => match ($state) {
                'draft' => 'gray', 'submitted' => 'warning', 'approved' => 'info', 'published' => 'success', default => 'gray',
            });
        $columns[] = TextColumn::make('usage')->label(__('feedback.rating_usage'))
            ->state(fn (SurveyVersion $record): string => self::isReadyForUse($record) ? 'ready' : 'unused')
            ->formatStateUsing(fn (string $state): string => __('feedback.rating_usage_states.'.$state))
            ->badge()->color(fn (string $state): string => $state === 'ready' ? 'success' : 'gray');
        $columns[] = TextColumn::make('created_at')->label(__('feedback.revision_created'))->dateTime()->sortable();

        $table = parent::table($table);
        foreach ($table->getRecordActions() as $action) {
            $action->extraModalWindowAttributes(['class' => 'eg-rating-question-modal']);
            if ($action->getName() === 'preview') {
                $action->visible(fn (SurveyVersion $record): bool => self::canShowQuestionActions($record))
                    ->modalContent(function (SurveyVersion $record) {
                        Access::check(auth()->user(), 'survey.read');

                        return view('filament.partials.survey-preview', [
                            'version' => $record->load('questions.options', 'survey'),
                            'source' => static::previewSource(),
                            'includeDisabled' => true,
                        ]);
                    });
            }
        }

        return $table->recordActions([
            ...array_values(array_filter($table->getRecordActions(), fn (Action $action): bool => $action->getName() === 'publish')),
            ...array_values(array_filter($table->getRecordActions(), fn (Action $action): bool => $action->getName() === 'preview')),
            Action::make('viewRating')->label(__('feedback.details'))->icon('heroicon-o-eye')
                ->extraModalWindowAttributes(['class' => 'eg-rating-question-modal'])
                ->authorize(fn (): bool => auth()->user()?->can('survey.read') ?? false)
                ->visible(fn (SurveyVersion $record): bool => self::canShowQuestionActions($record))
                ->modalContent(fn (SurveyVersion $record) => view('filament.partials.rating-question-details', [
                    'version' => $record->load('questions.options', 'survey'),
                ]))->modalSubmitAction(false),
            Action::make('editRating')->label(__('feedback.edit_question'))->icon('heroicon-o-pencil-square')
                ->authorize(fn (): bool => auth()->user()?->can('survey.edit') ?? false)
                ->visible(fn (SurveyVersion $record): bool => self::canShowQuestionActions($record))
                ->url(fn (SurveyVersion $record): string => static::getUrl('edit', ['record' => $record])),
        ])->headerActions([
            Action::make('createRating')->label(__('feedback.create_rating_question'))->icon('heroicon-o-plus')->visible(fn () => auth()->user()->can('survey.edit'))->url(static::getUrl('create')),
        ])->columns($columns)->filters([
            Filter::make('history_dates')->schema([
                FilterFields::dateTime('from', __('feedback.from')),
                FilterFields::dateTime('until', __('feedback.until')),
            ])->columns(2)->query(fn (Builder $query, array $data): Builder => ReportFilters::applyDateRange($query, $data, 'created_at')),
        ], layout: FiltersLayout::AboveContent)->filtersFormColumns(1)
            ->filtersResetActionPosition(FiltersResetActionPosition::Footer)
            ->filtersApplyAction(fn (Action $action): Action => $action->label(__('feedback.question_apply_filters'))->icon('heroicon-o-magnifying-glass'))
            ->filtersResetAction(fn (Action $action): Action => $action->hidden())
            ->extraAttributes(['class' => 'eg-rating-questions-table']);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListRatingQuestions::route('/'), 'create' => Pages\EditRatingQuestion::route('/create'), 'edit' => Pages\EditRatingQuestion::route('/{record}/edit')];
    }
}

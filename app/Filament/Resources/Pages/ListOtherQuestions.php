<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\FeedbackCenter;
use App\Filament\Resources\OtherQuestionResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Components\Attributes\Unexposed;

class ListOtherQuestions extends ListRecords
{
    protected static string $resource = OtherQuestionResource::class;

    #[Unexposed]
    public function getBreadcrumbs(): array
    {
        return [FeedbackCenter::getUrl() => __('feedback.feedback_center'), __('feedback.other_questions')];
    }

    public function applyTableFilters(): void
    {
        $this->getTableFiltersForm()->getState();
        parent::applyTableFilters();
    }
}

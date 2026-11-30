<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Pages\FeedbackCenter;
use App\Filament\Resources\RatingQuestionResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Components\Attributes\Unexposed;

class ListRatingQuestions extends ListRecords
{
    protected static string $resource = RatingQuestionResource::class;

    #[Unexposed]
    public function getBreadcrumbs(): array
    {
        return [FeedbackCenter::getUrl() => __('feedback.feedback_center'), __('feedback.rating_questions')];
    }
}

<?php

namespace App\Filament\Pages;

use App\Filament\Resources\FeedbackResource;

class FeedbackReports extends Customers
{
    protected static ?string $slug = 'feedback-reports';

    protected static bool $shouldRegisterNavigation = false;

    public static function entryUrl(): string
    {
        return static::canAccess() ? static::getUrl() : FeedbackResource::getUrl();
    }

    public function getTitle(): string
    {
        return __('feedback.feedback_report');
    }
}

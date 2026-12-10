<x-filament-panels::page>
    <div class="eg-dashboard-page">
    <nav class="eg-customer-detail-breadcrumb eg-feedback-breadcrumb" aria-label="{{ __('feedback.dashboard') }}">
        <a href="{{ \App\Filament\Pages\FeedbackCenter::getUrl() }}">{{ __('feedback.feedback_center') }}</a>
        <span aria-hidden="true">›</span>
        <span aria-current="page">{{ __('feedback.dashboard') }}</span>
    </nav>
    @include('filament.partials.feedback-tabs', ['active' => 'dashboard'])
    @php
        $summary = $this->summary();
        $customerTotal = $this->customerTotal();
        $genderSummary = $this->respondentGenders();
        $genderRows = [
            ['key' => 'Female', 'label' => __('feedback.gender_values.Female'), 'color' => '#1c6398'],
            ['key' => 'Male', 'label' => __('feedback.gender_values.Male'), 'color' => '#6ed2e4'],
            ['key' => 'Unspecified', 'label' => __('feedback.gender_unspecified'), 'color' => '#cbd5e1'],
        ];
        $genderStops = [];
        $genderOffset = 0;
        foreach ($genderRows as $row) {
            $genderEnd = $genderOffset + ($genderSummary['total'] ? 100 * $genderSummary['counts'][$row['key']] / $genderSummary['total'] : 0);
            $genderStops[] = $row['color'].' '.$genderOffset.'% '.$genderEnd.'%';
            $genderOffset = $genderEnd;
        }
        $colors = [5 => '#14b8a6', 4 => '#3b82f6', 3 => '#ec4899', 2 => '#f59e0b', 1 => '#facc15'];
        $stops = [];
        $offset = 0;
        foreach ([5, 4, 3, 2, 1] as $rating) {
            $end = $offset + ($summary['rating_count'] ? 100 * $summary['distribution'][$rating] / $summary['rating_count'] : 0);
            $stops[] = $colors[$rating].' '.$offset.'% '.$end.'%';
            $offset = $end;
        }
        $choices = $this->choiceSummary();
        $recent = $this->recentFeedback();
    @endphp
    <p data-dashboard-export-status role="status" aria-live="polite" class="eg-dashboard-export-status" hidden></p>
    <div class="eg-dashboard" data-dashboard-capture>
        <div class="eg-dashboard-top">
            <section class="eg-dashboard-overview">
                <div class="eg-dashboard-filter-panel">{{ $this->filtersForm }}</div>
                <section class="eg-dashboard-customer-total" aria-label="{{ __('feedback.customer_total_title') }}">
                    <div class="eg-dashboard-customer-metrics">
                        <article class="eg-dashboard-card" aria-labelledby="dashboard-customer-total-title">
                            <div class="eg-dashboard-card-heading"><h2 id="dashboard-customer-total-title">{{ __('feedback.customer_total_title') }}</h2><span class="eg-dashboard-icon"><x-filament::icon icon="heroicon-o-user-group" /></span></div>
                            <p class="eg-dashboard-number">{{ $customerTotal['total'] === null ? '—' : number_format($customerTotal['total']) }}</p>
                            <p class="eg-dashboard-muted">{{ __('feedback.customer_total_hint') }}</p>
                        </article>
                        <article class="eg-dashboard-card eg-dashboard-customer-answered" aria-labelledby="dashboard-customer-answered-title">
                            <div class="eg-dashboard-card-heading"><h2 id="dashboard-customer-answered-title">{{ __('feedback.customer_answered_title') }}</h2><span class="eg-dashboard-icon"><x-filament::icon icon="heroicon-o-chat-bubble-left-right" /></span></div>
                            <p class="eg-dashboard-number">{{ number_format($customerTotal['answered']) }}</p>
                            <p class="eg-dashboard-muted">{{ __('feedback.customer_answered_hint') }}</p>
                        </article>
                        <article class="eg-dashboard-card eg-dashboard-customer-unanswered" aria-labelledby="dashboard-customer-unanswered-title">
                            <div class="eg-dashboard-card-heading"><h2 id="dashboard-customer-unanswered-title">{{ __('feedback.customer_unanswered_title') }}</h2><span class="eg-dashboard-icon"><x-filament::icon icon="heroicon-o-clock" /></span></div>
                            <p class="eg-dashboard-number">{{ $customerTotal['unanswered'] === null ? '—' : number_format($customerTotal['unanswered']) }}</p>
                            <p class="eg-dashboard-muted">{{ __('feedback.customer_unanswered_estimate_hint') }}</p>
                            @if($customerTotal['total'] !== null && $customerTotal['answered'] > $customerTotal['total'])
                                <p class="eg-dashboard-muted" role="status">{{ __('feedback.customer_participation_mismatch') }}</p>
                            @endif
                        </article>
                    </div>
                    <div class="eg-dashboard-customer-total-status" role="status">
                        @if($customerTotal['updated_at'])
                            <p class="eg-dashboard-muted">{{ __('feedback.customer_total_updated') }} <time datetime="{{ $customerTotal['updated_at'] }}">{{ \Carbon\CarbonImmutable::parse($customerTotal['updated_at'])->setTimezone('Asia/Vientiane')->format('d/m/Y H:i') }}</time></p>
                        @endif
                        @if($customerTotal['status'] !== 'ready')
                            <p class="eg-dashboard-muted">{{ __('feedback.customer_total_status.'.$customerTotal['status']) }}</p>
                        @endif
                    </div>
                </section>
                <div class="eg-dashboard-summary">
                    <div class="eg-dashboard-stat-stack">
                        <article class="eg-dashboard-card eg-dashboard-stat">
                            <div class="eg-dashboard-card-heading">
                                <h2>{{ __('feedback.average') }}</h2>
                                <span class="eg-dashboard-icon" aria-hidden="true">
                                    <svg class="eg-dashboard-metric-icon" viewBox="0 0 32 32" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                                        <path transform="translate(16 9)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                        <path transform="translate(8 23)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                        <path transform="translate(24 23)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                    </svg>
                                </span>
                            </div>
                            <p class="eg-dashboard-number">{{ $summary['average'] === null ? __('feedback.no_data') : number_format($summary['average'], 2).' / 5.0' }}</p>
                        </article>
                        <article class="eg-dashboard-card eg-dashboard-stat">
                            <div class="eg-dashboard-card-heading">
                                <h2>{{ __('feedback.csat_score') }}</h2>
                                <span class="eg-dashboard-icon" aria-hidden="true">
                                    <svg class="eg-dashboard-metric-icon" viewBox="0 0 32 32" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                                        <rect x="3" y="22" width="6" height="9" rx=".5" />
                                        <rect x="13" y="11" width="6" height="20" rx=".5" />
                                        <rect x="23" y="18" width="6" height="13" rx=".5" />
                                        <path transform="translate(6 17) scale(.52)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                        <path transform="translate(16 5) scale(.52)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                        <path transform="translate(26 13) scale(.52)" d="m0-7 2.1 4.8h5.2L3.1 1.1l1.4 5.2L0 3.2l-4.5 3.1 1.4-5.2-4.2-3.3h5.2Z" />
                                    </svg>
                                </span>
                            </div>
                            <p class="eg-dashboard-number">{{ $summary['csat'] === null ? __('feedback.no_data') : number_format($summary['csat'], 1).'%' }}</p>
                        </article>
                    </div>
                    <article class="eg-dashboard-card">
                        <div class="eg-dashboard-card-heading">
                            <h2>{{ __('feedback.respondent_gender_title') }}</h2>
                            <span class="eg-dashboard-icon" aria-hidden="true">
                                <svg class="eg-dashboard-metric-icon" viewBox="0 0 32 32" fill="currentColor" xmlns="http://www.w3.org/2000/svg">
                                    <circle cx="7.5" cy="7" r="4.8" />
                                    <circle cx="24.5" cy="7" r="4.8" />
                                    <path d="M1 23v-5a6.5 6.5 0 0 1 13 0v8Zm30 0v-5a6.5 6.5 0 0 0-13 0v8Z" />
                                    <g stroke="var(--dashboard-blue)" stroke-width="1.2">
                                        <circle cx="16" cy="12" r="5.4" />
                                        <path d="M7 29v-6a9 9 0 0 1 18 0v6a26 26 0 0 1-18 0Z" />
                                    </g>
                                </svg>
                            </span>
                        </div>
                        <div class="eg-dashboard-responders eg-dashboard-genders">
                            <div class="eg-dashboard-ring eg-dashboard-gender-ring" role="img"
                                aria-label="{{ __('feedback.respondent_gender_chart', ['female' => $genderSummary['counts']['Female'], 'male' => $genderSummary['counts']['Male'], 'unspecified' => $genderSummary['counts']['Unspecified']]) }}"
                                style="background: {{ $genderSummary['total'] ? 'conic-gradient('.implode(', ', $genderStops).')' : '#edf0f3' }}">
                                <div><strong>{{ number_format($genderSummary['total']) }}</strong><span>{{ __('feedback.respondents') }}</span></div>
                            </div>
                            <div class="eg-dashboard-gender-table-wrap">
                                <table class="eg-dashboard-table eg-dashboard-gender-table" aria-label="{{ __('feedback.respondent_gender_title') }}">
                                    <thead><tr><th scope="col">{{ __('feedback.gender') }}</th><th scope="col">{{ __('feedback.respondents') }}</th><th scope="col">%</th></tr></thead>
                                    <tbody>
                                        @foreach ($genderRows as $row)
                                            <tr>
                                                <th scope="row"><span class="eg-dashboard-dot" style="background: {{ $row['color'] }}" aria-hidden="true"></span>{{ $row['label'] }}</th>
                                                <td>{{ number_format($genderSummary['counts'][$row['key']]) }}</td>
                                                <td>{{ $genderSummary['total'] ? number_format($genderSummary['percentages'][$row['key']], 1).'%' : '—' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        @if (! $genderSummary['total'])<p class="eg-dashboard-muted">{{ __('feedback.no_data') }}</p>@endif
                    </article>
                </div>
            </section>
        </div>
        <div class="eg-dashboard-grid">
            <section class="eg-dashboard-card eg-dashboard-score-card" aria-labelledby="dashboard-score-heading">
                <h2 id="dashboard-score-heading">{{ __('feedback.score_distribution_title') }}</h2>
                <div class="eg-dashboard-distribution">
                    <div class="eg-dashboard-ring" role="img" aria-label="{{ __('feedback.dashboard_total_column') }}: {{ number_format($summary['rating_count']) }}" style="background: {{ $summary['rating_count'] ? 'conic-gradient('.implode(', ', $stops).')' : '#edf0f3' }}"><div><span>{{ __('feedback.dashboard_total_column') }}</span><strong>{{ number_format($summary['rating_count']) }}</strong></div></div>
                    <table class="eg-dashboard-table">
                        <thead><tr><th scope="col">{{ __('feedback.dashboard_rating_column') }}</th><th scope="col">{{ __('feedback.dashboard_total_column') }}</th><th scope="col">%</th></tr></thead>
                        <tbody>@foreach([5, 4, 3, 2, 1] as $rating)
                            <tr data-rating-level="{{ $rating }}"><th scope="row"><span class="eg-dashboard-score-label"><span class="eg-dashboard-dot" style="background: {{ $colors[$rating] }}"></span><span>{{ $rating }} {{ __('feedback.dashboard_star') }} ({{ __('feedback.score_satisfaction.'.$rating) }})</span></span></th><td>{{ number_format($summary['distribution'][$rating]) }}</td><td>{{ number_format($summary['rating_count'] ? 100 * $summary['distribution'][$rating] / $summary['rating_count'] : 0, 1) }}%</td></tr>
                        @endforeach</tbody>
                    </table>
                </div>
                @if(! $summary['rating_count'])<p class="eg-dashboard-muted">{{ __('feedback.question_hint') }}</p>@endif
            </section>
            <div class="eg-dashboard-chart">
                @livewire(\App\Filament\Widgets\Trend::class, ['pageFilters' => $this->dataFilters()], key('dashboard-trend'))
            </div>
            <section class="eg-dashboard-card">
                <h2>{{ __('feedback.choices') }}</h2>
                <div class="eg-dashboard-choice-list">
                    @forelse(($choices['options'] ?? []) as $choice)
                        <div><div class="eg-dashboard-choice-label"><span>{{ $choice['label'] }}</span><strong>{{ $choice['percent'] === null ? '—' : number_format($choice['percent'], 1).'%' }} ({{ number_format($choice['count']) }})</strong></div>
                        <div class="eg-dashboard-progress" role="progressbar" aria-label="{{ $choice['label'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $choice['percent'] ?? 0 }}"><span style="width: {{ $choice['percent'] ?? 0 }}%"></span></div></div>
                    @empty<p class="eg-dashboard-muted">{{ __('feedback.no_data') }}</p>@endforelse
                </div>
            </section>
            @can('feedback.read')
                <section class="eg-dashboard-card eg-dashboard-latest-feedback">
                    <h2>{{ __('feedback.latest') }} Text Feedback</h2>
                    <div class="eg-dashboard-feedback-list">
                        @forelse($recent as $response)
                            <article class="eg-dashboard-feedback">
                                <div class="eg-dashboard-feedback-content">
                                    @can('customer_identity.read')
                                        <div class="eg-dashboard-feedback-heading"><strong>{{ $response->customer_name ?: '—' }}</strong></div>
                                    @endcan
                                    @foreach($response->answers->filter(fn ($answer) => filled($answer->text_value)) as $answer)
                                        <p>“{{ $answer->text_value }}”</p>
                                    @endforeach
                                    <time datetime="{{ $response->received_at->toIso8601String() }}">{{ $response->received_at->setTimezone('Asia/Vientiane')->format('d/m/Y H:i') }}</time>
                                </div>
                                @php($ratingAnswer = isset($this->filters['question_id']) ? $response->answers->firstWhere('question_id', $this->filters['question_id']) : $response->answers->firstWhere('rating_value', '!=', null))
                                @if($ratingAnswer?->rating_value)
                                    <span class="eg-dashboard-stars" role="img" aria-label="{{ $ratingAnswer->rating_value }} / 5">
                                        @for($star = 1; $star <= 5; $star++)
                                            <x-filament::icon icon="heroicon-s-star" @class(['eg-dashboard-star-empty' => $star > $ratingAnswer->rating_value]) />
                                        @endfor
                                    </span>
                                @endif
                            </article>
                        @empty<p class="eg-dashboard-muted">{{ __('feedback.no_data') }}</p>@endforelse
                    </div>
                </section>
            @endcan
        </div>
    </div>
    </div>
</x-filament-panels::page>

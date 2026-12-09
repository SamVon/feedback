<div class="eg-rating-details">
    <p><strong>{{ __('feedback.survey') }}:</strong> {{ $version->survey->name }} · v{{ $version->version }}</p>
    @foreach ($version->questions->where('type', 'rating') as $question)
        <section>
            <h3>{{ $question->label[app()->getLocale()] ?? $question->label['en'] }}</h3>
            <p>{{ __('feedback.question_status') }}: {{ $question->enabled ? __('feedback.popup_yes') : __('feedback.popup_no') }}</p>
            @foreach (range(5, 1) as $rating)
                <div>
                    <strong>{{ __('feedback.stars_count', ['count' => $rating]) }}</strong>
                    <ul>
                        @forelse ($question->options->where('rating_value', $rating) as $option)
                            <li>{{ $option->label[app()->getLocale()] ?? $option->label['en'] }}</li>
                        @empty
                            <li>—</li>
                        @endforelse
                    </ul>
                </div>
            @endforeach
        </section>
    @endforeach
</div>

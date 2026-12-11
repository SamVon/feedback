<div class="eg-customer-answer-values eg-customer-answer-values-{{ $answerField }}">
    @if ($response = $getRecord()->latestFilteredResponse)
        <ul>
            @foreach ($response->answers as $answer)
                <li title="{{ $answer->question->label[app()->getLocale()] ?? $answer->question->label['en'] }}">
                    @switch($answerField)
                        @case('question')
                            {{ $answer->question->label[app()->getLocale()] ?? $answer->question->label['en'] }}
                            @break
                        @case('rating')
                            @if ($answer->rating_value !== null)
                                <span class="eg-customer-stars" role="img" aria-label="{{ $answer->rating_value }} / 5">
                                    @for ($star = 1; $star <= 5; $star++)<span @class(['eg-customer-star-empty' => $star > $answer->rating_value]) aria-hidden="true">★</span>@endfor
                                </span>
                                @unless ($getLivewire() instanceof \App\Filament\Pages\FeedbackReports)
                                    <span class="eg-customer-rating-value">{{ $answer->rating_value }} / 5</span>
                                @endunless
                            @else
                                —
                            @endif
                            @break
                        @case('selected_answers')
                            @forelse ($answer->options as $option)
                                <div>{{ $option->label[app()->getLocale()] ?? $option->label['en'] }}</div>
                            @empty
                                —
                            @endforelse
                            @break
                        @case('feedback_text')
                            {{ filled($answer->text_value) ? $answer->text_value : '—' }}
                            @break
                    @endswitch
                </li>
            @endforeach
        </ul>
    @else
        <span>—</span>
    @endif
</div>

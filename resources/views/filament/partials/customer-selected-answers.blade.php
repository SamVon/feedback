@php
    $answers = $getRecord()->latestFilteredResponse?->answers;
    $choices = $answers?->filter(fn ($answer) => $answer->options->isNotEmpty());
@endphp
<div class="eg-feedback-answer-cell">
    @if ($choices?->isNotEmpty())
        <ul>
            @foreach ($choices as $answer)
                @foreach ($answer->options as $option)
                    @php($label = $option->label[app()->getLocale()] ?? $option->label['en'])
                    <li title="{{ $answer->question->label[app()->getLocale()] ?? $answer->question->label['en'] }} · {{ $label }}"><span class="eg-feedback-truncate">{{ $label }}</span></li>
                @endforeach
            @endforeach
        </ul>
    @else
        <span>—</span>
    @endif
</div>

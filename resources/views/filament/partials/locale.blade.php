<div class="eg-locale" aria-label="Language">
    <a href="{{ route('staff.locale', 'lo') }}" @if (app()->getLocale() === 'lo') aria-current="true" @endif>ລາວ</a>
    <a href="{{ route('staff.locale', 'en') }}" @if (app()->getLocale() === 'en') aria-current="true" @endif>EN</a>
</div>

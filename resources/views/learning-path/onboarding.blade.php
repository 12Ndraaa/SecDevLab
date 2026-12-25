@extends('layouts.academy')

@section('title', __('academy.onboarding.title').' | '.config('app.name'))
@section('hide_footer', '1')

@section('content')
<div class="sdl-onboarding">
    <header class="sdl-onboarding__head">
        <img src="/content/images/logos/secdevlab-mascot.png?v={{ @filemtime(public_path('content/images/logos/secdevlab-mascot.png')) ?: '1' }}" alt="" width="64" height="64">
        <div>
            <span class="vla-badge vla-badge--orange">{{ __('academy.onboarding.badge') }}</span>
            <h1>{{ __('academy.onboarding.title') }}</h1>
            <p class="vla-muted">{{ __('academy.onboarding.intro') }}</p>
        </div>
    </header>

    @if ($errors->any())
        <div class="vla-alert vla-alert--error" role="alert">{{ __('academy.onboarding.error') }}</div>
    @endif

    <form method="POST" action="/onboarding">
        @csrf
        @if ($returnUrl !== '')
            <input type="hidden" name="returnurl" value="{{ $returnUrl }}">
        @endif

        @foreach ($questions as $question => $answers)
            <fieldset class="vla-card sdl-question">
                <legend><span class="vla-step-num">{{ $loop->iteration }}/{{ $loop->count }}</span> {{ __("academy.onboarding.questions.{$question}.title") }}</legend>
                <div class="vla-grid vla-grid--{{ count($answers) === 4 ? 2 : 3 }} sdl-choices">
                    @foreach ($answers as $answer)
                        <label class="sdl-choice">
                            <input type="radio" name="{{ $question }}" value="{{ $answer }}" required @checked(old($question, $user->onboarding_answers[$question] ?? null) === $answer)>
                            <span>
                                <strong>{{ __("academy.onboarding.questions.{$question}.answers.{$answer}.label") }}</strong>
                                <small>{{ __("academy.onboarding.questions.{$question}.answers.{$answer}.hint") }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach

        <div class="sdl-onboarding__actions">
            <button type="submit" class="vla-btn vla-btn--primary">{{ __('academy.onboarding.submit') }}</button>
            <button type="submit" name="skip" value="1" formnovalidate class="vla-btn vla-btn--ghost">{{ __($user->learning_track ? 'academy.onboarding.cancel' : 'academy.onboarding.skip') }}</button>
        </div>
        <p class="vla-muted-sm">{{ __('academy.onboarding.free') }}</p>
    </form>
</div>
@endsection

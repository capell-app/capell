@if ($film->transcriptUrl !== null)
    <a
        href="{{ $film->transcriptUrl }}"
        >{{ __('capell-frontend::video.read_transcript') }}</a
    >
@else
    <button
        type="button"
        data-film-read
    >
        {{ __('capell-frontend::video.read_transcript') }}
    </button>
@endif

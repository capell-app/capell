@if ($player->transcript !== null)
    <details
        class="capell-film-transcript"
        data-film-transcript
    >
        <summary>
            {{ __('capell-frontend::video.transcript_of', ['title' => $player->title]) }}
        </summary>
        <div
            @if ($player->transcriptLanguage !== null) lang="{{ $player->transcriptLanguage }}" @endif
        >
            {!! nl2br(e($player->transcript)) !!}
        </div>
    </details>
@endif

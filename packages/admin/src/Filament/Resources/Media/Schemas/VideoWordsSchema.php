<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Media\Schemas;

use Capell\Admin\Filament\Components\Forms\FileUpload;
use Capell\Core\Data\Media\VideoCaptionsData;
use Capell\Core\Data\Media\VideoWordsData;
use Capell\Core\Exceptions\CaptionsFileRefusedException;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\CaptionsFile;
use Capell\Core\Support\Media\VideoChapters;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Http\UploadedFile;

/**
 * What a video shows and says in one language: the fields of the media library. The stored
 * captions never travel through the form; only a new file does, and it is read before it is kept.
 */
final class VideoWordsSchema
{
    /** @return array<int, mixed> */
    public static function make(int $languageId, string $languageName, bool $readOnly): array
    {
        $words = static fn (Media $record): ?VideoWordsData => $languageId > 0 ? $record->videoWords($languageId) : null;
        $captions = static fn (Media $record): ?VideoCaptionsData => $words($record)?->captions;

        return [
            Callout::make(__('capell-admin::media.video_words_missing', ['language' => $languageName]))
                ->description(__('capell-admin::media.video_words_missing_help'))
                ->warning()
                ->visible(static fn (Media $record): bool => ! $captions($record) instanceof VideoCaptionsData && $words($record)?->transcript === null),
            Textarea::make('description')
                ->label(__('capell-admin::media.video_description'))
                ->helperText(__('capell-admin::media.video_description_help'))
                ->rows(3)
                ->maxLength(2000),
            FileUpload::make('captions_upload')
                ->label(__('capell-admin::media.video_captions'))
                ->helperText(static fn (Media $record): string => $captions($record) instanceof VideoCaptionsData
                    ? (string) __('capell-admin::media.video_captions_replace_help')
                    : (string) __('capell-admin::media.video_captions_help'))
                ->aboveContent(static fn (Media $record): array => ($stored = $captions($record)) instanceof VideoCaptionsData ? [
                    Text::make($stored->name)->weight('medium')->color('neutral'),
                    Text::make(trans_choice('capell-admin::media.video_captions_facts', $stored->lines, ['language' => $languageName, 'count' => $stored->lines])),
                ] : [])
                ->maxSize(intdiv(CaptionsFile::MaximumBytes, 1024))
                ->storeFiles(false)
                ->preventFilePathTampering()
                ->getUploadedFileUsing(static fn (): ?array => null)
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }

                    if (! in_array(strtolower($value->getClientOriginalExtension()), ['vtt', 'srt'], true)) {
                        $fail(__('capell::message.captions_unreadable'));

                        return;
                    }

                    try {
                        self::read($value);
                    } catch (CaptionsFileRefusedException $captionsFileRefusedException) {
                        $fail($captionsFileRefusedException->getMessage());
                    }
                }),
            Checkbox::make('captions_remove')
                ->label(__('capell-admin::media.video_captions_remove'))
                ->visible(static fn (Media $record): bool => $captions($record) instanceof VideoCaptionsData),
            Textarea::make('transcript')
                ->label(__('capell-admin::media.video_transcript'))
                ->rows(5)
                ->maxLength(200_000)
                ->belowContent($readOnly ? [] : [
                    Action::make('fillTranscript')
                        ->label(__('capell-admin::media.video_transcript_fill'))
                        ->link()
                        ->requiresConfirmation(static fn (Get $get): bool => filled($get('transcript')))
                        ->modalDescription(__('capell-admin::media.video_transcript_fill_confirm'))
                        ->action(static function (Get $get, Set $set, Media $record, Action $action) use ($captions): void {
                            $upload = $get('captions_upload');
                            $upload = is_array($upload) ? reset($upload) : $upload;

                            try {
                                $source = $upload instanceof UploadedFile ? self::read($upload) : $captions($record);
                            } catch (CaptionsFileRefusedException $captionsFileRefusedException) {
                                self::sayWhyNot($action, $captionsFileRefusedException->getMessage());

                                return;
                            }

                            if (! $source instanceof VideoCaptionsData) {
                                self::sayWhyNot($action, (string) __('capell-admin::media.video_transcript_fill_none'));

                                return;
                            }

                            $set('transcript', CaptionsFile::transcript($source));
                        }),
                ]),
            Textarea::make('chapters')
                ->label(__('capell-admin::media.video_chapters'))
                ->helperText(__('capell-admin::media.video_chapters_help'))
                ->placeholder(__('capell-admin::media.video_chapters_example'))
                ->rows(4)
                ->maxLength(10_000)
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    $line = VideoChapters::firstWrongLine(is_string($value) ? $value : null);

                    if ($line !== null) {
                        $fail(__('capell-admin::media.video_chapters_invalid', ['line' => $line]));
                    }
                }),
        ];
    }

    private static function read(UploadedFile $file): VideoCaptionsData
    {
        return CaptionsFile::read($file->getClientOriginalName(), (string) $file->get());
    }

    private static function sayWhyNot(Action $action, string $reason): void
    {
        $action->failureNotificationTitle($reason);
        $action->sendFailureNotification();
    }
}

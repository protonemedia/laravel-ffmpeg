<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing\Concerns;

use ProtoneMedia\LaravelFFMpeg\Testing\FakeCommand;

/**
 * Rejects the outputs FFmpeg refuses to write, such as odd 4:2:0 sizes and codecs a muxer does not accept.
 *
 * @internal
 */
trait RejectsOutputs
{
    /**
     * The codecs each muxer accepts for the stream types it restricts.
     */
    protected const array MUXER_CODECS = [
        'webm' => ['video' => ['vp8', 'vp9', 'av1'], 'audio' => ['vorbis', 'opus'], 'subtitle' => ['webvtt']],
        'mp3' => ['audio' => ['mp3']],
    ];

    /**
     * The error each muxer writes when it gets a codec it does not accept.
     */
    protected const array MUXER_ERRORS = [
        'webm' => 'Only VP8 or VP9 or AV1 video and Vorbis or Opus audio and WebVTT subtitles are supported for WebM.',
        'mp3' => 'Invalid audio stream. Exactly one MP3 audio stream is required.',
    ];

    /**
     * The encoder FFmpeg picks by default for each codec that refuses odd 4:2:0 dimensions.
     */
    protected const array DEFAULT_ENCODERS = ['h264' => 'libx264', 'hevc' => 'libx265'];

    /**
     * Get the diagnostics FFmpeg writes when it refuses to write an output with the given streams, if it does.
     *
     * @param  list<array<string, mixed>>  $streams
     * @param  array{path: string, options: list<array{0: string, 1: string|null}>}  $destination
     */
    protected function rejection(array $streams, array $destination, int $number): ?string
    {
        $failed = array_find($streams, fn (array $stream): bool => isset($stream['error']));

        if ($failed !== null) {
            return $failed['error'];
        }

        return $this->unsupportedCodec($streams, $destination, $number) ?? $this->oddDimensions($streams);
    }

    /**
     * Get the diagnostics of a muxer that does not accept the codec of one of the streams, if any.
     *
     * @param  list<array<string, mixed>>  $streams
     * @param  array{path: string, options: list<array{0: string, 1: string|null}>}  $destination
     */
    protected function unsupportedCodec(array $streams, array $destination, int $number): ?string
    {
        $muxer = FakeCommand::value($destination['options'], 'f')
            ?? strtolower(pathinfo($destination['path'], PATHINFO_EXTENSION));

        $codecs = self::MUXER_CODECS[$muxer] ?? [];

        $unsupported = array_any($streams, fn (array $stream): bool => isset($codecs[$stream['type']])
            && ! in_array($stream['codec'], $codecs[$stream['type']], true));

        if (! $unsupported) {
            return null;
        }

        return static::diagnostic($muxer, self::MUXER_ERRORS[$muxer]).static::diagnostic(
            "out#{$number}/{$muxer}",
            'Could not write header (incorrect codec parameters ?): Invalid argument',
        );
    }

    /**
     * Get the diagnostics of an encoder that refuses odd dimensions for subsampled video, if any stream has them.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function oddDimensions(array $streams): ?string
    {
        foreach ($streams as $stream) {
            $encoder = $stream['encoder'] ?? self::DEFAULT_ENCODERS[$stream['codec']] ?? null;

            if (! in_array($encoder, ['libx264', 'libx265'], true)) {
                continue;
            }

            // A 4:2:0 pixel format halves both dimensions of the chroma planes and a 4:2:2
            // format only halves the width, while 4:4:4 keeps full chroma at any size.
            $format = (string) ($stream['pixelFormat'] ?? 'yuv420p');
            $halvesWidth = ! str_contains($format, '444');
            $halvesHeight = $halvesWidth && ! str_contains($format, '422');
            $oddWidth = $halvesWidth && $stream['width'] % 2 !== 0;
            $oddHeight = $halvesHeight && $stream['height'] % 2 !== 0;

            if ($oddWidth || $oddHeight) {
                $dimension = $oddWidth ? 'width' : 'height';
                $size = "{$stream['width']}x{$stream['height']}";

                return static::diagnostic($encoder, "{$dimension} not divisible by 2 ({$size})");
            }
        }

        return null;
    }
}

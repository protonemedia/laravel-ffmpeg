<?php

namespace ProtoneMedia\LaravelFFMpeg\Concerns;

use Illuminate\Support\Str;
use InvalidArgumentException;
use ProtoneMedia\LaravelFFMpeg\Execution\CommandCompiler;

/**
 * Compile the FFmpeg options of an output.
 *
 * @internal
 */
trait CompilesOutputArguments
{
    /**
     * The pixel format libx264 encodes with unless the user chooses one.
     */
    protected const DEFAULT_PIXEL_FORMAT = 'yuv420p';

    /**
     * Compile the FFmpeg options of the output, using the given callback to compile each filter.
     */
    public function outputArguments(callable $compileFilter, array $maps): array
    {
        $this->validateOutputSettings();

        return [
            ...$this->clipArguments(),
            ...$this->mapArguments($maps),
            ...$this->encoderArguments($compileFilter),
            ...$this->trackEncoderArguments($compileFilter),
            ...$this->metadataArguments(),
            ...$this->defaultArguments(),
            ...$this->outputOptions,
        ];
    }

    /**
     * Ensure the track selection, rate control and copied streams are consistent.
     */
    protected function validateOutputSettings(): void
    {
        $this->ensureSingleRateControl($this->video);

        if ($this->maps !== [] && ($this->omitAudio || $this->omitVideo)) {
            throw new InvalidArgumentException('Use maps alone to omit tracks when explicit mapping is enabled.');
        }

        if ($this->maps === [] && $this->omitAudio && ($this->omitVideo || $this->holdsAudioOnly())) {
            throw new InvalidArgumentException('An export must select audio or video.');
        }

        foreach ([[$this->video, $this->videoFilters], [$this->audio, $this->audioFilters]] as [$encoding, $filters]) {
            $this->ensureCopyIsUnmodified($encoding, $filters);
        }

        foreach ($this->videoStreams as $overrides) {
            $encoding = array_replace($this->video, $overrides);

            $this->ensureSingleRateControl($encoding);
            $this->ensureCopyIsUnmodified($encoding, $this->videoFilters);
        }

        foreach ($this->audioStreams as $overrides) {
            $this->ensureCopyIsUnmodified(array_replace($this->audio, $overrides), $this->audioFilters);
        }

        $this->validateCopyOptions();
        $this->ensureFastStartIsSupported();
    }

    /**
     * Ensure fast start only targets a container whose index the MP4 muxer can move.
     */
    protected function ensureFastStartIsSupported(): void
    {
        // Every other muxer silently ignores the MP4 flags, so we will reject fast start
        // before encoding, instead of publishing a file that still needs its index.
        if ($this->fastStart && ! $this->supportsFastStart()) {
            throw new InvalidArgumentException(
                'Fast start requires an MP4 or QuickTime destination with an mp4, m4v, m4a, mov, or 3gp extension.'
            );
        }
    }

    /**
     * Compile the output seek and duration of the clip.
     */
    protected function clipArguments(): array
    {
        if ($this->clip === null) {
            return [];
        }

        $options = [];

        if ($this->clip['seek'] === 'accurate') {
            $options[] = '-ss';
            $options[] = CommandCompiler::timestamp($this->clip['start']);
        }

        if ($this->clip['duration'] !== null) {
            $options[] = '-t';
            $options[] = CommandCompiler::timestamp($this->clip['duration']);
        }

        return $options;
    }

    /**
     * Compile the stream maps and the metadata and chapter sources.
     */
    protected function mapArguments(array $maps): array
    {
        $options = [];

        foreach ($maps as $map) {
            // FFmpeg 9's metadata selector would read a trailing "?" as part of its value,
            // so we will give the optional marker a colon of its own.
            if (! str_ends_with($map, ':?')) {
                $map = Str::replaceEnd('?', ':?', $map);
            }

            $options[] = '-map';
            $options[] = $map;
        }

        $options[] = '-map_metadata';
        $options[] = (string) ($this->metadataSource ?? 0);
        $options[] = '-map_chapters';
        $options[] = (string) $this->chapterSourceOrDefault();

        return $options;
    }

    /**
     * Compile the encoder settings and filters shared by all video and audio tracks.
     */
    protected function encoderArguments(callable $compileFilter): array
    {
        $options = [];

        foreach ([
            ['v', $this->videoEncoding(), $this->videoFilters],
            ['a', $this->audio, $this->audioFilters],
        ] as [$type, $encoding, $filters]) {
            foreach ($encoding as $name => $value) {
                $option = match ($name) {
                    'codec' => 'c', 'bitrate' => 'b', default => $name
                };
                $options[] = "-{$option}:{$type}";
                $options[] = (string) $value;
            }

            if ($filters !== []) {
                $options[] = "-filter:{$type}";
                $options[] = implode(',', array_map($compileFilter, $filters));
            }
        }

        return $options;
    }

    /**
     * Compile the encoder settings and filters of individual output tracks.
     */
    protected function trackEncoderArguments(callable $compileFilter): array
    {
        $options = [];

        foreach ([
            ['v', $this->videoTrackEncodings(), $this->videoFilters],
            ['a', $this->audioStreams, $this->audioFilters],
        ] as [$type, $streams, $baseFilters]) {
            foreach ($streams as $track => $encoding) {
                foreach ($encoding as $name => $value) {
                    if ($name === 'filters') {
                        $options[] = "-filter:{$type}:{$track}";
                        $options[] = implode(',', array_map($compileFilter, [...$baseFilters, ...$value]));

                        continue;
                    }

                    $option = match ($name) {
                        'codec' => 'c', 'bitrate' => 'b', default => $name
                    };
                    $options[] = "-{$option}:{$type}:{$track}";
                    $options[] = (string) $value;
                }
            }
        }

        return $options;
    }

    /**
     * Get the encoder settings shared by every video track, with libx264's default pixel format.
     */
    protected function videoEncoding(): array
    {
        // libx264 keeps a 10-bit, 4:2:2 or 4:4:4 source format, which yields High 10 or
        // higher profiles that browsers cannot play. So we will encode the 8-bit 4:2:0
        // format of the High profile unless the user chose a pixel format.
        if (! $this->needsDefaultPixelFormat($this->video)) {
            return $this->video;
        }

        return [...$this->video, 'pix_fmt' => self::DEFAULT_PIXEL_FORMAT];
    }

    /**
     * Get the encoder overrides of individual video tracks, with libx264's default pixel format.
     */
    protected function videoTrackEncodings(): array
    {
        // The shared settings already give every track the default when they use libx264,
        // so only a track that switches to libx264 itself needs a pixel format of its own.
        if ($this->needsDefaultPixelFormat($this->video)) {
            return $this->videoStreams;
        }

        return array_map(function (array $overrides): array {
            if (! $this->needsDefaultPixelFormat(array_replace($this->video, $overrides))) {
                return $overrides;
            }

            return [...$overrides, 'pix_fmt' => self::DEFAULT_PIXEL_FORMAT];
        }, $this->videoStreams);
    }

    /**
     * Determine if the given encoding uses libx264 without a pixel format chosen by the user.
     */
    protected function needsDefaultPixelFormat(array $encoding): bool
    {
        if (($encoding['codec'] ?? null) !== 'libx264' || isset($encoding['pix_fmt'])) {
            return false;
        }

        return ! array_any(
            $this->outputOptions,
            fn ($token): bool => (bool) preg_match('/^-pix_fmt(?::|$)/', $token),
        );
    }

    /**
     * Compile the container metadata, stream metadata and dispositions.
     */
    protected function metadataArguments(): array
    {
        $options = [];

        foreach ($this->metadata as $key => $value) {
            $options[] = '-metadata';
            $options[] = "{$key}={$value}";
        }

        foreach ($this->streamMetadata as [$stream, $key, $value]) {
            $options[] = "-metadata:s:{$stream}";
            $options[] = "{$key}={$value}";
        }

        foreach ($this->dispositions as [$stream, $flags]) {
            $options[] = "-disposition:{$stream}";
            $options[] = $flags;
        }

        return $options;
    }

    /**
     * Compile the frame rate mode and thread count the output options do not set.
     */
    protected function defaultArguments(): array
    {
        $options = [];

        if (! $this->omitVideo
            && ($this->video['codec'] ?? null) !== 'copy'
            && ! array_any(
                $this->outputOptions,
                fn ($token): int|false => preg_match('/^-(?:r|fpsmax|fps_mode)(?::|$)/', $token),
            )) {
            $options[] = '-fps_mode:v';
            $options[] = 'passthrough';
        }

        // A published config replaces the package's whole ffmpeg array, so the threads key may
        // be missing. We will fall back to the default then, and omit the option only when the
        // key is explicitly false or null.
        $threads = config('laravel-ffmpeg.ffmpeg.threads', 12);

        if ($threads !== false && $threads !== null && ! in_array('-threads', $this->outputOptions, true)) {
            $options[] = '-threads';
            $options[] = (string) $threads;
        }

        return $options;
    }

    /**
     * Ensure the given encoding does not combine a target bitrate with CRF.
     */
    protected function ensureSingleRateControl(array $encoding): void
    {
        if (isset($encoding['bitrate'], $encoding['crf'])) {
            throw new InvalidArgumentException('Choose either a target bitrate or CRF, not both.');
        }
    }

    /**
     * Ensure a copied stream has no filters, encoder settings, or accurate clipping.
     */
    protected function ensureCopyIsUnmodified(array $encoding, array $filters): void
    {
        if (($encoding['codec'] ?? null) !== 'copy') {
            return;
        }

        if ($filters !== []) {
            throw new InvalidArgumentException('Copied streams cannot have filters.');
        }

        if (count($encoding) > 1) {
            throw new InvalidArgumentException('Copied streams cannot have encoder settings.');
        }

        if ($this->clip !== null && $this->clip['seek'] === 'accurate') {
            throw new InvalidArgumentException('Copied streams cannot use accurate clipping.');
        }
    }

    /**
     * Ensure no encoder output option targets a copied stream.
     */
    protected function validateCopyOptions(): void
    {
        $encoderOptions = [
            'preset', 'tune', 'profile', 'level', 'pix_fmt', 'maxrate', 'minrate', 'bufsize',
            'g', 'keyint_min', 'sc_threshold', 'bf', 'refs', 'ar', 'ac', 'q', 'r', 'fpsmax', 'x264-params',
            'x265-params', 'svtav1-params', 'cpu-used', 'deadline', 'row-mt', 'rc', 'cq', 'rc-lookahead', 'spatial-aq',
            'temporal-aq', 'aq-strength', 'color_primaries', 'color_trc', 'colorspace', 'color_range',
            'compression_level', 'sample_fmt', 'channel_layout', 'strict',
        ];

        foreach (CommandCompiler::pairs($this->outputOptions) as [$flag]) {
            $parts = explode(':', substr($flag, 1));

            if (! in_array($parts[0], $encoderOptions, true)) {
                continue;
            }

            foreach ([
                ['v', $this->video, $this->videoStreams],
                ['a', $this->audio, $this->audioStreams],
            ] as [$type, $base, $streams]) {
                if (isset($parts[1]) && $parts[1] !== $type) {
                    continue;
                }

                if (isset($parts[2])) {
                    $encodings = [array_replace($base, $streams[(int) $parts[2]] ?? [])];
                } else {
                    $encodings = [
                        $base, ...array_map(fn ($override): array => array_replace($base, $override), $streams),
                    ];
                }

                if (array_any($encodings, fn ($encoding): bool => ($encoding['codec'] ?? null) === 'copy')) {
                    throw new InvalidArgumentException('Copied streams cannot have encoder output options.');
                }
            }
        }
    }
}

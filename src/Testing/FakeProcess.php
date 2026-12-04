<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Illuminate\Support\Arr;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Execution\Workspace;
use ProtoneMedia\LaravelFFMpeg\Progress;
use ProtoneMedia\LaravelFFMpeg\Testing\Concerns\AnswersProbes;
use ProtoneMedia\LaravelFFMpeg\Testing\Concerns\ListsCapabilities;
use ProtoneMedia\LaravelFFMpeg\Testing\Concerns\RejectsOutputs;

/**
 * Answers one FFmpeg or FFprobe command the way the binary would, without running a process.
 *
 * @internal
 */
class FakeProcess
{
    use AnswersProbes, ListsCapabilities, RejectsOutputs;

    /**
     * The capability categories a test may add names to.
     */
    public const array CAPABILITIES = [
        'encoders', 'muxers', 'filters', 'bitstream_filters', 'hardware_accelerators', 'input_protocols',
        'output_protocols',
    ];

    /**
     * The codec each encoder produces.
     */
    protected const array CODECS = [
        'libx264' => 'h264', 'h264_nvenc' => 'h264', 'h264_qsv' => 'h264', 'h264_vaapi' => 'h264',
        'h264_videotoolbox' => 'h264', 'libx265' => 'hevc', 'hevc_nvenc' => 'hevc', 'hevc_qsv' => 'hevc',
        'hevc_vaapi' => 'hevc', 'hevc_videotoolbox' => 'hevc', 'libvpx' => 'vp8', 'libvpx-vp9' => 'vp9',
        'libsvtav1' => 'av1', 'libaom-av1' => 'av1', 'librav1e' => 'av1', 'av1_nvenc' => 'av1',
        'libmp3lame' => 'mp3', 'libopus' => 'opus', 'libvorbis' => 'vorbis', 'libfdk_aac' => 'aac',
    ];

    /**
     * The video and audio codecs a container gets when the command names no encoder.
     */
    protected const array DEFAULT_CODECS = [
        'mp4' => ['h264', 'aac'], 'mov' => ['h264', 'aac'], 'm4v' => ['h264', 'aac'], 'm4a' => [null, 'aac'],
        'mkv' => ['h264', 'vorbis'], 'webm' => ['vp9', 'opus'], 'mp3' => [null, 'mp3'], 'wav' => [null, 'pcm_s16le'],
        'flac' => [null, 'flac'], 'ogg' => ['theora', 'vorbis'], 'opus' => [null, 'opus'], 'gif' => ['gif', null],
        'png' => ['png', null], 'jpg' => ['mjpeg', null], 'jpeg' => ['mjpeg', null], 'avi' => ['mpeg4', 'mp3'],
    ];

    /**
     * Create a new fake process instance.
     */
    public function __construct(
        protected readonly FFMpegFake $fake,
        protected readonly array $command,
        protected readonly string $directory,
        protected readonly string $phase,
        protected readonly ?Workspace $workspace,
        protected readonly array $destinations = [],
    ) {}

    /**
     * Answer the command.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    public function run(): array
    {
        $tool = $this->isProbe() ? 'ffprobe' : 'ffmpeg';
        $listing = $this->listing($tool);

        if ($listing !== null) {
            return $this->result(0, $listing);
        }

        return $tool === 'ffprobe' ? $this->probe() : $this->encode();
    }

    /**
     * Determine if the command runs FFprobe rather than FFmpeg.
     */
    protected function isProbe(): bool
    {
        if (array_intersect($this->command, ['-print_format', '-of', '-show_streams', '-show_entries']) !== []) {
            return true;
        }

        return $this->command[0] === config('laravel-ffmpeg.ffprobe.binaries', 'ffprobe')
            && $this->command[0] !== config('laravel-ffmpeg.ffmpeg.binaries', 'ffmpeg');
    }

    /**
     * Get the result of the command.
     *
     * @param  list<float>  $progress
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function result(int $exitCode, string $output = '', string $diagnostics = '', array $progress = []): array
    {
        return ['exitCode' => $exitCode, 'output' => $output, 'diagnostics' => $diagnostics, 'progress' => $progress];
    }

    /**
     * Answer an FFmpeg command by writing the outputs it would write.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function encode(): array
    {
        $command = FakeCommand::parse($this->command, $this->directory);
        $inputs = [];
        $tags = [];
        $carried = null;

        foreach ($command->inputs as $input) {
            $media = $this->media($input['path'], $input['options']);

            // FFmpeg first reads an RTSP camera while staging its snapshot or running a live
            // session, so we will let any failure of the camera fail that read, the way an
            // unreachable camera does.
            $phases = [$media->failure['phase'] ?? null, Progress::STAGING, 'live'];

            if ($media->failure !== null && in_array($this->phase, $phases, true)) {
                return $this->fail($media);
            }

            $inputs[] = $this->inputStreams($media, $input['options']);
            $tags[] = $media->metadata['format']['tags'] ?? [];
            $carried ??= $media->failure;
        }

        $failure = $this->phase === Progress::ENCODING ? $this->fake->failureFor($this->destinations) : null;

        if ($failure instanceof FakeMedia) {
            return $this->fail($failure);
        }

        // An analysis pass writes the intermediate file the encoding pass reads, such as the
        // prepared frames of a GIF, so we will let that file carry the failure of its input.
        $output = new FakeOutput($this->directory, $this->phase === Progress::ANALYSIS ? $carried : null);

        return $this->writeOutputs($command, $inputs, $tags, $output);
    }

    /**
     * Write every output of the command, failing like FFmpeg when an output cannot be encoded.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @param  list<array<string, string>>  $tags  The container tags of each input.
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function writeOutputs(FakeCommand $command, array $inputs, array $tags, FakeOutput $output): array
    {
        $decoded = collect($inputs)
            ->map(fn (array $streams): array => array_map($this->decoded(...), $streams))
            ->all();
        $labels = FakeFilters::graph(FakeCommand::value($command->global, 'filter_complex', 'lavfi'), $decoded);

        foreach ($command->outputs as $number => $destination) {
            $streams = $this->outputStreams($destination['options'], $destination['path'], $inputs, $labels);

            if ($streams === []) {
                return $this->result(1, diagnostics: "[out#{$number}] Output file does not contain any stream\n");
            }

            $rejection = $this->rejection($streams, $destination, $number);

            if ($rejection !== null) {
                return $this->result(1, diagnostics: $rejection);
            }

            $output->write(
                $destination['path'],
                $destination['options'],
                $streams,
                $this->containerTags($destination['options'], $tags),
            );
        }

        $progress = in_array('progress', array_column($command->global, 0), true)
            ? [0, $output->duration / 2, $output->duration]
            : [];

        return $this->result(0, diagnostics: $output->diagnostics, progress: $progress);
    }

    /**
     * Get the fake media FFmpeg or FFprobe reads at the given path with the given input options.
     */
    protected function media(string $path, array $options): FakeMedia
    {
        $format = FakeCommand::value($options, 'f');

        if ($format === 'concat') {
            return $this->concatenation(FakeCommand::path($path, $this->directory));
        }

        if ($format === 'image2' && str_contains($path, '%')) {
            $frameRate = FakeFilters::number(FakeCommand::value($options, 'framerate')) ?: 25;

            return $this->sequence(FakeCommand::path($path, $this->directory), $frameRate);
        }

        if (str_contains($path, '://')) {
            return $this->fake->mediaFor($path, $this->workspace);
        }

        return $this->fake->mediaFor(FakeCommand::path($path, $this->directory), $this->workspace);
    }

    /**
     * Describe an FFconcat manifest as the streams of its first file for the total duration.
     */
    protected function concatenation(string $path): FakeMedia
    {
        $first = null;
        $durations = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match("/\\Afile '(.+)'\\z/", $line, $match)) {
                $file = FakeCommand::path($match[1], dirname($path));
                $media = $this->fake->mediaFor(realpath($file) ?: $file, $this->workspace);
                $first ??= $media;
                $durations[] = (float) ($media->metadata['format']['duration'] ?? 0);
            } elseif (preg_match('/\Aduration ([0-9.]+)\z/', $line, $match) && $durations !== []) {
                $durations[array_key_last($durations)] = (float) $match[1];
            }
        }

        $first ??= FakeMedia::video();
        $duration = array_sum($durations);
        $streams = array_map(
            fn (array $stream): array => [...$stream, 'duration' => sprintf('%.6F', $duration)],
            $first->metadata['streams'],
        );

        return new FakeMedia(FakeMedia::document($streams, $duration, 'concat'), $first->failure);
    }

    /**
     * Describe a numbered image sequence as a video with one frame per image.
     */
    protected function sequence(string $pattern, float $frameRate): FakeMedia
    {
        $files = glob(preg_replace('/%0?\d*d/', '*', $pattern)) ?: [];
        $size = $files === [] ? false : @getimagesize($files[0]);
        $jpeg = ($size[2] ?? null) === IMAGETYPE_JPEG;
        $duration = max(1, count($files)) / $frameRate;

        return new FakeMedia(FakeMedia::document([FakeMedia::stream('video', [
            'codec_name' => $jpeg ? 'mjpeg' : 'png',
            'width' => $size[0] ?? 1920,
            'height' => $size[1] ?? 1080,
            'avg_frame_rate' => FakeMedia::rate($frameRate),
            'duration' => $duration,
        ])], $duration, 'image2'));
    }

    /**
     * Get the simulated streams of an input, after its loop, frame rate and seek options.
     *
     * @return list<array<string, mixed>>
     */
    protected function inputStreams(FakeMedia $media, array $options): array
    {
        $loops = FakeCommand::value($options, 'loop') === '1' || FakeCommand::value($options, 'stream_loop') === '-1';
        $frameRate = FakeFilters::number(FakeCommand::value($options, 'framerate'));
        $autorotate = FakeCommand::value($options, 'noautorotate') === null;
        $streams = [];

        foreach ($this->simulate($media->metadata) as $stream) {
            if ($stream['type'] === 'video' && $frameRate !== null) {
                $stream['frameRate'] = $frameRate;
            }

            $stream['autorotate'] = $autorotate;

            // A still image has no duration of its own. FFmpeg reads it as a single frame,
            // or as an endless video when the input loops it until the output stops it.
            $stream['duration'] = match (true) {
                $loops => INF,
                $stream['duration'] === null => 1 / ($stream['frameRate'] ?: 25),
                default => $stream['duration'],
            };

            $streams[] = $this->clip($stream, $options);
        }

        return $streams;
    }

    /**
     * Convert FFprobe metadata to the simulated streams the filters work with.
     *
     * @return list<array<string, mixed>>
     */
    protected function simulate(array $metadata): array
    {
        $streams = [];

        foreach ($metadata['streams'] as $position => $stream) {
            $duration = $stream['duration'] ?? $metadata['format']['duration'] ?? null;

            $streams[] = [
                'index' => $stream['index'] ?? $position,
                'type' => $stream['codec_type'] ?? 'data',
                'codec' => $stream['codec_name'] ?? null,
                'width' => isset($stream['width']) ? (int) $stream['width'] : null,
                'height' => isset($stream['height']) ? (int) $stream['height'] : null,
                'frameRate' => $this->frameRate($stream),
                'sampleRate' => isset($stream['sample_rate']) ? (int) $stream['sample_rate'] : null,
                'channels' => isset($stream['channels']) ? (int) $stream['channels'] : null,
                'duration' => $duration === null ? null : (float) $duration,
                'bitrate' => isset($stream['bit_rate']) ? (int) $stream['bit_rate'] : null,
                'pixelFormat' => $stream['pix_fmt'] ?? null,
                'rotation' => $this->rotation($stream),
                'disposition' => $stream['disposition'] ?? [],
                'tags' => $stream['tags'] ?? [],
            ];
        }

        return $streams;
    }

    /**
     * Get the frames per second of an FFprobe stream: its average rate, or its base rate when it has none.
     */
    protected function frameRate(array $stream): ?float
    {
        $average = FakeFilters::number($stream['avg_frame_rate'] ?? null);

        if ($average !== null && $average > 0) {
            return $average;
        }

        return FakeFilters::number($stream['r_frame_rate'] ?? null);
    }

    /**
     * Get the display rotation of an FFprobe stream in degrees, such as the 90 of a portrait phone video.
     */
    protected function rotation(array $stream): ?int
    {
        foreach ($stream['side_data_list'] ?? [] as $sideData) {
            if (($sideData['side_data_type'] ?? null) === 'Display Matrix' && isset($sideData['rotation'])) {
                return (int) $sideData['rotation'];
            }
        }

        return null;
    }

    /**
     * Get the stream as FFmpeg decodes it, turned upright by its display rotation unless autorotation is off.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function decoded(array $stream): array
    {
        if (($stream['rotation'] ?? null) === null || ! $stream['autorotate']) {
            return $stream;
        }

        $sideways = abs($stream['rotation']) % 180 === 90;

        return [
            ...$stream,
            'width' => $sideways ? $stream['height'] : $stream['width'],
            'height' => $sideways ? $stream['width'] : $stream['height'],
            'rotation' => null,
        ];
    }

    /**
     * Cut the stream to the seek, duration and end options of an input or output.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function clip(array $stream, array $options): array
    {
        $start = FakeFilters::number(FakeCommand::value($options, 'ss')) ?? 0;
        $length = FakeFilters::number(FakeCommand::value($options, 't'));
        $end = FakeFilters::number(FakeCommand::value($options, 'to'));
        $duration = max(0, $stream['duration'] - $start);

        if ($end !== null) {
            $duration = min($duration, max(0, $end - $start));
        }

        if ($length !== null) {
            $duration = min($duration, $length);
        }

        return [...$stream, 'duration' => $duration];
    }

    /**
     * Get the streams an output maps, encodes and filters.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @param  array<string, array<string, mixed>>  $labels
     * @return list<array<string, mixed>>
     */
    protected function outputStreams(array $options, string $path, array $inputs, array $labels): array
    {
        $streams = [];

        foreach ($options as [$name, $value]) {
            if ($name === 'map') {
                array_push($streams, ...$this->mapped($value, $inputs, $labels));
            }
        }

        if (! in_array('map', array_column($options, 0), true)) {
            $streams = $this->defaultStreams($inputs, $labels);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $tracks = [];
        $encoded = [];

        foreach ($streams as $stream) {
            // Options such as -vn and -an drop every stream of their type from the output.
            if (FakeCommand::value($options, $stream['type'][0].'n') !== null) {
                continue;
            }

            $tracks[$stream['type']] = ($tracks[$stream['type']] ?? -1) + 1;

            $encoded[] = $this->encodeStream($stream, $options, $tracks[$stream['type']], $extension);
        }

        return $this->tagStreams($this->resolveDurations($encoded, $options), $options);
    }

    /**
     * Apply the tags and dispositions the output options set on its streams.
     *
     * @param  list<array<string, mixed>>  $streams
     * @return list<array<string, mixed>>
     */
    protected function tagStreams(array $streams, array $options): array
    {
        // A stream specifier of an output option counts the streams of the output, so we will
        // select from the output streams numbered by their position.
        $positions = array_map(fn (array $stream, int $position): array => [...$stream, 'index' => $position],
            $streams, array_keys($streams));

        // Omitting the metadata source stops FFmpeg from copying the stream tags as well,
        // so only the tags the output options set remain on the streams.
        if (FakeCommand::value($options, 'map_metadata') === '-1') {
            $streams = array_map(fn (array $stream): array => [...$stream, 'tags' => []], $streams);
        }

        foreach ($options as [$name, $value]) {
            if (preg_match('/\Ametadata:s:(.+)\z/', $name, $match)) {
                foreach (FakeFilters::select($positions, $match[1]) as ['index' => $position]) {
                    $streams[$position]['tags'] = $this->tag($streams[$position]['tags'], (string) $value);
                }
            }

            // FFmpeg replaces every flag of the stream with the given ones, and 0 clears them.
            if (preg_match('/\Adisposition:(.+)\z/', $name, $match)) {
                $flags = $value === '0' ? [] : explode('+', (string) $value);

                foreach (FakeFilters::select($positions, $match[1]) as ['index' => $position]) {
                    $cleared = array_fill_keys(array_keys($streams[$position]['disposition']), 0);

                    $streams[$position]['disposition'] = array_fill_keys($flags, 1) + $cleared
                        + ['default' => 0, 'forced' => 0, 'attached_pic' => 0];
                }
            }
        }

        return $streams;
    }

    /**
     * Get the container tags of an output: those of its metadata source, with the tags its options set.
     *
     * @param  list<array<string, string>>  $sources  The container tags of each input.
     * @return array<string, string>
     */
    protected function containerTags(array $options, array $sources): array
    {
        $tags = $sources[(int) (FakeCommand::value($options, 'map_metadata') ?? 0)] ?? [];

        foreach ($options as [$name, $value]) {
            if (in_array($name, ['metadata', 'metadata:g'], true)) {
                $tags = $this->tag($tags, (string) $value);
            }
        }

        return $tags;
    }

    /**
     * Set a tag written as key=value, or remove it when the value is empty, as FFmpeg does.
     *
     * @param  array<string, string>  $tags
     * @return array<string, string>
     */
    protected function tag(array $tags, string $assignment): array
    {
        [$key, $value] = explode('=', $assignment, 2) + [1 => ''];

        if ($value === '') {
            return Arr::except($tags, $key);
        }

        $tags[$key] = $value;

        return $tags;
    }

    /**
     * Get the streams the given map selects from a graph label or an input.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @param  array<string, array<string, mixed>>  $labels
     * @return list<array<string, mixed>>
     */
    protected function mapped(string $map, array $inputs, array $labels): array
    {
        if (str_starts_with($map, '[')) {
            $label = trim($map, '[]');

            return isset($labels[$label]) ? [$labels[$label]] : [];
        }

        [$input, $specifier] = explode(':', rtrim($map, ':?'), 2) + [1 => ''];

        return FakeFilters::select($inputs[(int) $input] ?? [], $specifier);
    }

    /**
     * Get the streams FFmpeg selects for an output without maps: the first video and audio stream.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @param  array<string, array<string, mixed>>  $labels
     * @return list<array<string, mixed>>
     */
    protected function defaultStreams(array $inputs, array $labels): array
    {
        if ($labels !== []) {
            return [end($labels)];
        }

        $streams = collect($inputs)->flatten(1);

        return collect(['video', 'audio'])
            ->map(fn (string $type): ?array => $streams->firstWhere('type', $type))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Apply the encoder, filters, format options and clip of the output to one of its streams.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function encodeStream(array $stream, array $options, int $track, string $extension): array
    {
        $type = $stream['type'];
        $encoder = FakeCommand::streamValue($options, 'c', $type, $track);
        $filters = FakeCommand::streamValue($options, 'filter', $type, $track);

        $stream['codec'] = match (true) {
            $encoder === 'copy' => $stream['codec'],
            $encoder !== null => self::CODECS[$encoder] ?? $encoder,
            default => self::DEFAULT_CODECS[$extension][$type === 'video' ? 0 : 1] ?? $stream['codec'],
        };

        if ($encoder !== 'copy') {
            $stream = FakeFilters::applyChain($this->decoded($stream), $filters);
        }

        if ($type === 'video') {
            $stream = $this->videoFormat($stream, $options, $track);
        }

        if ($type === 'audio') {
            $stream = $this->audioFormat($stream, $options, $track);
        }

        $bitrate = $this->bitrate(FakeCommand::streamValue($options, 'b', $type, $track));

        $stream['bitrate'] = $bitrate ?? $stream['bitrate'];
        $stream['encoder'] = $encoder;
        $stream['filters'] = $filters;

        return $this->clip($stream, $options);
    }

    /**
     * Apply the frame size and frame rate options of the output to a video stream.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function videoFormat(array $stream, array $options, int $track): array
    {
        $size = (string) FakeCommand::streamValue($options, 's', 'video', $track);
        $frameRate = FakeFilters::number(FakeCommand::streamValue($options, 'r', 'video', $track));

        if (preg_match('/\A(\d+)x(\d+)\z/', $size, $match)) {
            $stream['width'] = (int) $match[1];
            $stream['height'] = (int) $match[2];
        }

        $stream['frameRate'] = $frameRate ?? $stream['frameRate'];
        $stream['pixelFormat'] = FakeCommand::streamValue($options, 'pix_fmt', 'video', $track)
            ?? $stream['pixelFormat'];

        return $stream;
    }

    /**
     * Apply the sample rate and channel options of the output to an audio stream.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function audioFormat(array $stream, array $options, int $track): array
    {
        $rate = FakeCommand::streamValue($options, 'ar', 'audio', $track);
        $layout = FakeCommand::streamValue($options, 'ac', 'audio', $track)
            ?? FakeCommand::streamValue($options, 'ch_layout', 'audio', $track);

        $stream['sampleRate'] = $rate === null ? $stream['sampleRate'] : (int) $rate;
        $stream['channels'] = FakeFilters::channels($layout) ?? $stream['channels'];

        return $stream;
    }

    /**
     * Get the bits per second of an FFmpeg bitrate, such as 2500k or 5M.
     */
    protected function bitrate(?string $value): ?int
    {
        if ($value === null || ! preg_match('/\A([0-9.]+)([kKmM]?)\z/', $value, $match)) {
            return null;
        }

        $multiplier = match (strtolower($match[2])) {
            'k' => 1000,
            'm' => 1000000,
            default => 1,
        };

        return (int) round((float) $match[1] * $multiplier);
    }

    /**
     * Limit the streams to the frame limit and -shortest option of the output, and give endless streams its length.
     *
     * @param  list<array<string, mixed>>  $streams
     * @return list<array<string, mixed>>
     */
    protected function resolveDurations(array $streams, array $options): array
    {
        $frames = FakeCommand::value($options, 'frames:v', 'vframes', 'frames');

        if ($frames !== null) {
            $streams = array_map(fn (array $stream): array => $this->limitFrames($stream, (int) $frames), $streams);
        }

        $finite = collect($streams)->pluck('duration')->filter(fn (float $duration): bool => is_finite($duration));

        $duration = match (true) {
            $finite->isEmpty() => 10.0,
            FakeCommand::value($options, 'shortest') !== null => $finite->min(),
            default => $finite->max(),
        };

        // An endless stream runs as long as the output, and -shortest also ends every finite
        // stream at the end of the shortest one, so no stream may run past that duration.
        foreach ($streams as $index => $stream) {
            $streams[$index]['duration'] = min($stream['duration'], $duration);
        }

        return $streams;
    }

    /**
     * Limit a video stream to the given number of frames.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected function limitFrames(array $stream, int $frames): array
    {
        if ($stream['type'] !== 'video' || ! $stream['frameRate']) {
            return $stream;
        }

        return [...$stream, 'duration' => min($stream['duration'], $frames / $stream['frameRate'])];
    }

    /**
     * Get a diagnostic line the way the given FFmpeg component writes it, such as an encoder or a filter.
     *
     * @internal
     */
    public static function diagnostic(string $component, string $message): string
    {
        return "[{$component} @ 0x5f3a2c0] {$message}\n";
    }

    /**
     * Fail the command the way the failure of the given media describes.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function fail(FakeMedia $media): array
    {
        ['category' => $category, 'diagnostics' => $diagnostics] = $media->failure;

        // A timeout or a signal stops the process before it exits, so the process runner
        // throws for them itself, while every other failure is an exit code the package
        // classifies from the diagnostics, exactly as it does with the real binaries.
        if ($category === 'timeout') {
            throw new MediaException('The media process timed out.', $this->phase, 'timeout', $diagnostics);
        }

        if ($category === 'signal') {
            throw new MediaException(
                'The media process was terminated by signal [9].',
                $this->phase,
                'signal',
                $diagnostics,
            );
        }

        return $this->result(1, diagnostics: $diagnostics);
    }
}

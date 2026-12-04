<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Illuminate\Support\Arr;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Execution\Workspace;
use ProtoneMedia\LaravelFFMpeg\Progress;

/**
 * Answers one FFmpeg or FFprobe command the way the binary would, without running a process.
 *
 * @internal
 */
class FakeProcess
{
    /**
     * The release the fake binaries report.
     */
    protected const string RELEASE = '9.0.2';

    /**
     * The options that ask a binary for its version or one of its capability listings.
     */
    protected const array LISTINGS = [
        '-version', '-protocols', '-encoders', '-muxers', '-filters', '-bsfs', '-hwaccels',
    ];

    /**
     * The capability categories a test may add names to.
     */
    public const array CAPABILITIES = [
        'encoders', 'muxers', 'filters', 'bitstream_filters', 'hardware_accelerators', 'input_protocols',
        'output_protocols',
    ];

    /**
     * The input and output protocols the fake binaries list.
     */
    protected const array PROTOCOLS = [
        'input' => [
            'concat', 'crypto', 'data', 'file', 'http', 'https', 'pipe', 'rtmp', 'rtp', 'rtsp', 'tcp', 'tls', 'udp',
        ],
        'output' => ['crypto', 'file', 'http', 'https', 'pipe', 'rtp', 'tcp', 'tls', 'udp'],
    ];

    /**
     * The video, audio and subtitle encoders the fake FFmpeg lists.
     */
    protected const array ENCODERS = [
        'V' => ['libx264', 'libx265', 'libvpx', 'libvpx-vp9', 'libsvtav1', 'libaom-av1', 'mjpeg', 'png', 'gif', 'ffv1'],
        'A' => ['aac', 'libmp3lame', 'libopus', 'libvorbis', 'flac', 'pcm_s16le', 'pcm_f64le'],
        'S' => ['webvtt', 'mov_text', 'ass', 'srt'],
    ];

    /**
     * The muxers the fake FFmpeg lists.
     */
    protected const array MUXERS = [
        'adts', 'dash', 'flac', 'gif', 'hls', 'image2', 'ipod', 'matroska', 'mov', 'mp3', 'mp4', 'mpegts', 'null',
        'nut', 'ogg', 'opus', 's16le', 'wav', 'webm', 'webvtt',
    ];

    /**
     * The filters the fake FFmpeg lists.
     */
    protected const array FILTERS = [
        'adelay', 'aformat', 'amix', 'anull', 'apad', 'aresample', 'asetpts', 'atempo', 'atrim', 'colorchannelmixer',
        'concat', 'crop', 'drawbox', 'drawtext', 'format', 'fps', 'hstack', 'loudnorm', 'movie', 'overlay', 'pad',
        'palettegen', 'paletteuse', 'scale', 'setpts', 'settb', 'showwavespic', 'split', 'subtitles', 'tile', 'tpad',
        'transpose', 'trim', 'volume', 'volumedetect', 'vstack',
    ];

    /**
     * The bitstream filters the fake FFmpeg lists.
     */
    protected const array BITSTREAM_FILTERS = ['aac_adtstoasc', 'h264_mp4toannexb', 'hevc_mp4toannexb', 'null'];

    /**
     * The FFprobe options that take no value.
     */
    protected const array PROBE_FLAGS = [
        'show_format', 'show_streams', 'show_chapters', 'show_packets', 'show_frames', 'count_frames',
        'count_packets', 'hide_banner', 'show_programs', 'show_error',
    ];

    /**
     * The section of each list in the FFprobe output, as the -show_entries option names it.
     */
    protected const array SECTIONS = [
        'streams' => 'stream', 'packets' => 'packet', 'frames' => 'frame', 'chapters' => 'chapter',
    ];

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
     * The encoder FFmpeg picks by default for each codec that refuses odd 4:2:0 dimensions.
     */
    protected const array DEFAULT_ENCODERS = ['h264' => 'libx264', 'hevc' => 'libx265'];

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
     * Get the version or capability listing the command asks for, if it asks for one.
     */
    protected function listing(string $tool): ?string
    {
        $option = collect($this->command)->first(fn (string $token): bool => in_array($token, self::LISTINGS, true));

        return match ($option) {
            '-version' => "{$tool} version ".self::RELEASE." Copyright (c) 2000-2026 the FFmpeg developers\n",
            '-protocols' => "Supported file protocols:\nInput:\n  "
                .implode("\n  ", $this->listed('input_protocols', self::PROTOCOLS['input']))
                ."\nOutput:\n  ".implode("\n  ", $this->listed('output_protocols', self::PROTOCOLS['output']))."\n",
            '-encoders' => $this->encoders(),
            '-muxers' => $this->table('Formats:', '  E  %-15s Fake muxer', $this->listed('muxers', self::MUXERS)),
            '-filters' => $this->table(
                'Filters:',
                ' .. %-16s V->V       Fake filter',
                $this->listed('filters', self::FILTERS),
            ),
            '-bsfs' => "Bitstream filters:\n"
                .implode("\n", $this->listed('bitstream_filters', self::BITSTREAM_FILTERS))."\n",
            '-hwaccels' => implode("\n", [
                'Hardware acceleration methods:', ...$this->listed('hardware_accelerators', []),
            ])."\n\n",
            default => null,
        };
    }

    /**
     * Get the encoder listing of the fake FFmpeg.
     */
    protected function encoders(): string
    {
        $rows = [];

        foreach (self::ENCODERS as $type => $encoders) {
            foreach ($encoders as $encoder) {
                $rows[] = sprintf(' %s....D %-20s Fake encoder', $type, $encoder);
            }
        }

        $defaults = array_merge(...array_values(self::ENCODERS));

        // The package reads only the names of the encoders, so we will list the added ones as video.
        foreach (array_diff($this->fake->addedCapabilities('encoders'), $defaults) as $encoder) {
            $rows[] = sprintf(' V....D %-20s Fake encoder', $encoder);
        }

        return "Encoders:\n V..... = Video\n A..... = Audio\n S..... = Subtitle\n ------\n".implode("\n", $rows)."\n";
    }

    /**
     * Get the names the fake lists in the given capability category: its defaults and those the test added.
     *
     * @param  list<string>  $defaults
     * @return list<string>
     */
    protected function listed(string $category, array $defaults): array
    {
        return array_values(array_unique([...$defaults, ...$this->fake->addedCapabilities($category)]));
    }

    /**
     * Get a capability listing with the given header and one row in the given format per name.
     *
     * @param  list<string>  $names
     */
    protected function table(string $header, string $format, array $names): string
    {
        $rows = array_map(fn (string $name): string => sprintf($format, $name), $names);

        return "{$header}\n ------\n".implode("\n", $rows)."\n";
    }

    /**
     * Answer an FFprobe command with the metadata of its input.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function probe(): array
    {
        $options = $this->probeOptions();
        $media = $this->media((string) $this->command[array_key_last($this->command)], $options);

        if ($media->failure !== null && $media->failure['phase'] === Progress::PROBING) {
            return $this->fail($media);
        }

        $metadata = $this->selectStreams($media->metadata, FakeCommand::value($options, 'select_streams'));
        $entries = FakeCommand::value($options, 'show_entries');

        if (FakeCommand::value($options, 'read_intervals') !== null) {
            $metadata = $this->query($metadata, $options);
        }

        if ($entries !== null) {
            $metadata = $this->entries($metadata, $entries, array_column($options, 0));
        }

        return $this->result(0, json_encode($metadata, JSON_THROW_ON_ERROR));
    }

    /**
     * Get the options of the FFprobe command, which precede its input.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    protected function probeOptions(): array
    {
        $options = [];

        for ($index = 1; $index < count($this->command) - 1; $index++) {
            $name = ltrim($this->command[$index], '-');

            $options[] = in_array($name, self::PROBE_FLAGS, true)
                ? [$name, null]
                : [$name, $this->command[++$index] ?? null];
        }

        return $options;
    }

    /**
     * Keep only the streams of the metadata that match the given stream specifier, if any.
     */
    protected function selectStreams(array $metadata, ?string $specifier): array
    {
        if ($specifier === null) {
            return $metadata;
        }

        $selected = array_column(FakeFilters::select($this->simulate($metadata), $specifier), 'index');

        $metadata['streams'] = collect($metadata['streams'])
            ->filter(fn (array $stream): bool => in_array($stream['index'], $selected, true))
            ->values()
            ->all();

        return $metadata;
    }

    /**
     * Answer a probe query with the streams and the packets or frames within its read interval.
     */
    protected function query(array $metadata, array $options): array
    {
        $flags = array_column($options, 0);
        [$start, $end] = explode('%+', (string) FakeCommand::value($options, 'read_intervals')) + [1 => ''];
        $limit = str_starts_with($end, '#') ? (int) substr($end, 1) : null;
        $until = $limit === null ? (float) $start + (float) $end : INF;
        $keyframes = FakeCommand::value($options, 'skip_frame') === 'nokey';
        $data = ['streams' => []];
        $rows = ['packets' => [], 'frames' => []];

        foreach ($this->simulate($metadata) as $position => $stream) {
            $times = $this->packetTimes($stream, (float) $start, $until, $limit);
            $row = $metadata['streams'][$position];

            // Skipping every frame but the keyframes only changes what FFprobe decodes, so
            // the frames and their count shrink while the demuxed packets stay the same.
            $frames = $this->packets($stream, $times, $keyframes);

            if (in_array('count_frames', $flags, true)) {
                $row['nb_read_frames'] = (string) count($frames);
            }

            if (in_array('count_packets', $flags, true)) {
                $row['nb_read_packets'] = (string) count($times);
            }

            $data['streams'][] = $row;

            array_push($rows['packets'], ...$this->packets($stream, $times, false));
            array_push($rows['frames'], ...$frames);
        }

        foreach (['show_packets' => 'packets', 'show_frames' => 'frames'] as $flag => $section) {
            if (in_array($flag, $flags, true)) {
                $data[$section] = $rows[$section];
            }
        }

        foreach (['show_format' => 'format', 'show_chapters' => 'chapters'] as $flag => $section) {
            if (in_array($flag, $flags, true)) {
                $data[$section] = $metadata[$section] ?? [];
            }
        }

        return $data;
    }

    /**
     * Keep only the fields that the -show_entries option selects from each section, as FFprobe does.
     *
     * @param  list<string>  $flags  The names of the options of the command.
     */
    protected function entries(array $metadata, string $entries, array $flags): array
    {
        $fields = [];

        foreach (explode(':', $entries) as $entry) {
            [$section, $names] = explode('=', $entry, 2) + [1 => null];

            $fields[$section] = $names === null ? null : explode(',', $names);
        }

        foreach (self::SECTIONS as $key => $section) {
            $shown = in_array("show_{$key}", $flags, true);

            foreach ($metadata[$key] ?? [] as $index => $row) {
                $metadata[$key][$index] = $this->project($row, $section, $fields, $shown);
            }
        }

        if (isset($metadata['format'])) {
            $shown = in_array('show_format', $flags, true);

            $metadata['format'] = $this->project($metadata['format'], 'format', $fields, $shown);
        }

        return $metadata;
    }

    /**
     * Keep only the selected fields of one row of a section, and of its tags and dispositions.
     *
     * A section the command also shows in full keeps its tags and dispositions unless the entries select them.
     *
     * @param  array<string, list<string>|null>  $fields
     */
    protected function project(array $row, string $section, array $fields, bool $shown): array
    {
        $selected = $fields[$section] ?? null;

        if ($selected !== null) {
            $row = Arr::only($row, $shown ? [...$selected, 'tags', 'disposition'] : $selected);
        }

        foreach (['tags', 'disposition'] as $part) {
            $names = $fields["{$section}_{$part}"] ?? null;

            if ($names !== null && isset($row[$part])) {
                $row[$part] = Arr::only($row[$part], $names);
            }
        }

        return $row;
    }

    /**
     * Get the start time of every packet of the stream within the read interval.
     *
     * @param  array<string, mixed>  $stream
     * @return list<float>
     */
    protected function packetTimes(array $stream, float $start, float $until, ?int $limit): array
    {
        $end = min($until, $stream['duration'] ?? 10);
        $times = [];

        for ($time = $start; $time < $end - 1e-9; $time += $this->packetDuration($stream)) {
            if ($limit !== null && count($times) >= $limit) {
                break;
            }

            $times[] = $time;
        }

        return $times;
    }

    /**
     * Get the duration of one packet of the stream: one frame of video, or 1024 samples of audio.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function packetDuration(array $stream): float
    {
        if ($stream['type'] === 'audio') {
            return 1024 / ($stream['sampleRate'] ?: 48000);
        }

        return 1 / ($stream['frameRate'] ?: 25);
    }

    /**
     * Get the packet rows of the stream at the given times, with a video keyframe every two seconds.
     *
     * @param  array<string, mixed>  $stream
     * @param  list<float>  $times
     * @return list<array<string, mixed>>
     */
    protected function packets(array $stream, array $times, bool $keyframes): array
    {
        $interval = max(1, (int) round(2 / $this->packetDuration($stream)));
        $packets = [];

        foreach ($times as $index => $time) {
            $key = $stream['type'] !== 'video' || $index % $interval === 0;

            if ($keyframes && ! $key) {
                continue;
            }

            $packets[] = [
                'stream_index' => $stream['index'],
                'pts_time' => sprintf('%.6F', $time),
                'duration_time' => sprintf('%.6F', $this->packetDuration($stream)),
                'key_frame' => (int) $key,
                'flags' => $key ? 'K__' : '___',
            ];
        }

        return $packets;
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
        $decoded = array_map(fn (array $streams): array => array_map($this->decoded(...), $streams), $inputs);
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
        $duration = max(1, count($files)) / $frameRate;

        return new FakeMedia(FakeMedia::document([FakeMedia::stream('video', [
            'codec_name' => ($size[2] ?? IMAGETYPE_PNG) === IMAGETYPE_JPEG ? 'mjpeg' : 'png',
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
                'frameRate' => FakeFilters::number($stream['avg_frame_rate'] ?? null)
                    ?: FakeFilters::number($stream['r_frame_rate'] ?? null),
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

        $streams = collect($inputs)->flatten(1)->all();

        return array_values(array_filter([
            array_find($streams, fn (array $stream): bool => $stream['type'] === 'video'),
            array_find($streams, fn (array $stream): bool => $stream['type'] === 'audio'),
        ]));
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

        $finite = array_filter(array_column($streams, 'duration'), is_finite(...));

        $duration = match (true) {
            $finite === [] => 10.0,
            FakeCommand::value($options, 'shortest') !== null => min($finite),
            default => max($finite),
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

        return "[{$muxer} @ 0x5f3a2c0] ".self::MUXER_ERRORS[$muxer]."\n"
            ."[out#{$number}/{$muxer} @ 0x5f3a2c0] Could not write header (incorrect codec parameters ?): "
            ."Invalid argument\n";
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

                return "[{$encoder} @ 0x5f3a2c0] {$dimension} not divisible by 2 ({$size})\n";
            }
        }

        return null;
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

<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Writes the outputs of a fake FFmpeg command.
 *
 * Media files are placeholders that carry their simulated metadata, so probing them again reports
 * the encoded streams. Files the package reads itself, such as images, playlists, manifests and
 * statistics, are written in the format FFmpeg writes them.
 *
 * @internal
 */
class FakeOutput
{
    /**
     * The HLS and DASH codec string of each codec.
     */
    protected const array CODEC_STRINGS = [
        'h264' => 'avc1.640028', 'hevc' => 'hvc1.1.6.L93.90', 'av1' => 'av01.0.08M.08', 'vp9' => 'vp09.00.40.08',
        'aac' => 'mp4a.40.2', 'mp3' => 'mp4a.40.34', 'ac3' => 'ac-3', 'eac3' => 'ec-3', 'opus' => 'opus',
        'flac' => 'fLaC',
    ];

    /**
     * The longest output written so far, in seconds.
     */
    public float $duration = 0;

    /**
     * The diagnostics of the written outputs, such as the results of the volumedetect filter.
     */
    public string $diagnostics = '';

    /**
     * Create a new fake output instance.
     *
     * @param  array{phase: string, category: string, diagnostics: string}|null  $failure  The failure that
     *                                                                                     media outputs carry.
     */
    public function __construct(protected readonly string $directory, protected readonly ?array $failure = null) {}

    /**
     * Write an output with the given streams and container tags in the format its options and extension name.
     *
     * @param  list<array<string, mixed>>  $streams
     * @param  array<string, string>  $tags
     */
    public function write(string $path, array $options, array $streams, array $tags = []): void
    {
        $this->duration = max($this->duration, max(array_column($streams, 'duration')));

        $this->writeStatistics($options, $streams);

        $path = FakeCommand::path($path, $this->directory);
        $format = FakeCommand::value($options, 'f') ?? $this->format($path);

        // The null muxer discards the encoded streams, which is what analysis passes and
        // first passes of a two-pass encoding use, so there is nothing more to write.
        if ($format === 'null') {
            return;
        }

        $write = match ($format) {
            'hls' => $this->writeHls(...),
            'dash' => $this->writeDash(...),
            'webvtt' => $this->writeSubtitles(...),
            'image2', 'image2pipe' => $this->writeImages(...),
            's16le' => $this->writePcm(...),
            default => null,
        };

        // Every other format is a media file, which also carries the container tags of the output.
        if ($write === null) {
            $this->writeMedia($path, $options, $streams, $tags);

            return;
        }

        $write($path, $options, $streams);
    }

    /**
     * Get the format FFmpeg guesses from the extension of the given path.
     */
    protected function format(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'png', 'jpg', 'jpeg' => 'image2',
            'vtt' => 'webvtt',
            default => $extension,
        };
    }

    /**
     * Write the statistics of a first encoding pass, a loudness measurement and a volume detection.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeStatistics(array $options, array $streams): void
    {
        if (FakeCommand::streamValue($options, 'pass', 'video', 0) === '1') {
            $prefix = FakeCommand::streamValue($options, 'passlogfile', 'video', 0) ?? 'ffmpeg2pass';

            $this->put("{$prefix}-0.log", "#options: laravel-ffmpeg testing fake\n");
        }

        foreach ($streams as $stream) {
            $filters = (string) $stream['filters'];

            if (preg_match('/(?:^|,)volumedetect(?:,|$)/', $filters)) {
                $this->reportVolume($stream);
            }

            if (preg_match('/(?:^|,)(loudnorm=[^,]*)/', $filters, $match)) {
                $this->writeLoudness(FakeFilters::parse($match[1])[1]);
            }
        }
    }

    /**
     * Report the volume of the given audio stream the way the volumedetect filter does.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function reportVolume(array $stream): void
    {
        $samples = (int) round($stream['duration'] * ($stream['sampleRate'] ?: 48000)) * ($stream['channels'] ?: 1);

        foreach (['n_samples' => $samples, 'mean_volume' => '-20.0 dB', 'max_volume' => '-3.0 dB'] as $name => $value) {
            $this->diagnostics .= FakeProcess::diagnostic('Parsed_volumedetect_0', "{$name}: {$value}");
        }
    }

    /**
     * Write the statistics file of a loudnorm filter with the given options, if it names one.
     */
    protected function writeLoudness(array $options): void
    {
        if (! isset($options['stats_file'])) {
            return;
        }

        $integrated = (float) ($options['I'] ?? -24);
        $linear = ($options['linear'] ?? 'true') === 'true';

        $this->put($options['stats_file'], json_encode([
            'input_i' => '-20.00',
            'input_tp' => '-3.00',
            'input_lra' => '5.00',
            'input_thresh' => '-30.00',
            'output_i' => sprintf('%.2f', $integrated),
            'output_tp' => sprintf('%.2f', (float) ($options['TP'] ?? -2)),
            'output_lra' => sprintf('%.2f', (float) ($options['LRA'] ?? 7)),
            'output_thresh' => sprintf('%.2f', $integrated - 10),
            'normalization_type' => $linear ? 'linear' : 'dynamic',
            'target_offset' => '0.00',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * Write a placeholder media file that carries the metadata of the given streams and container tags.
     *
     * @param  list<array<string, mixed>>  $streams
     * @param  array<string, string>  $tags
     */
    protected function writeMedia(string $path, array $options, array $streams, array $tags): void
    {
        $start = (float) (FakeCommand::value($options, 'output_ts_offset') ?? 0);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $metadata = $this->metadata($streams, $extension, $start);

        $metadata['format']['tags'] = $tags;

        FakeMedia::write($path, $metadata, $this->failure);
    }

    /**
     * Get the FFprobe metadata of a file with the given streams.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function metadata(array $streams, string $extension, float $start = 0): array
    {
        $probed = array_map(fn (array $stream): array => FakeMedia::stream($stream['type'], array_filter([
            'codec_name' => $stream['codec'],
            'width' => $stream['width'],
            'height' => $stream['height'],
            'pix_fmt' => $stream['type'] === 'video' ? $stream['pixelFormat'] : null,
            'avg_frame_rate' => $stream['frameRate'] ? FakeMedia::rate($stream['frameRate']) : null,
            'sample_rate' => $stream['sampleRate'],
            'channels' => $stream['channels'],
            'bit_rate' => $stream['bitrate'] === null ? null : (string) $stream['bitrate'],
            'duration' => $stream['duration'],
            'start_time' => $start,
            'side_data_list' => $this->sideData($stream),
            'disposition' => $stream['disposition'],
            'tags' => $stream['tags'],
        ], fn (mixed $value): bool => $value !== null)), $streams);

        return FakeMedia::document($probed, max(array_column($streams, 'duration')), $extension, $start);
    }

    /**
     * Get the side data of a stream, which is the display matrix of a stream copied with its rotation.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function sideData(array $stream): ?array
    {
        if ($stream['rotation'] === null) {
            return null;
        }

        return [['side_data_type' => 'Display Matrix', 'rotation' => $stream['rotation']]];
    }

    /**
     * Write the media playlist, segments, initialization file and stream information of an HLS variant.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeHls(string $path, array $options, array $streams): void
    {
        $fragmented = FakeCommand::value($options, 'hls_segment_type') === 'fmp4';
        $version = $fragmented ? 7 : 3;
        $durations = $this->segmentDurations(
            max(array_column($streams, 'duration')),
            (float) (FakeCommand::value($options, 'hls_time') ?: 2),
        );
        $lines = [
            '#EXTM3U',
            "#EXT-X-VERSION:{$version}",
            '#EXT-X-TARGETDURATION:'.(int) round(max($durations)),
            '#EXT-X-MEDIA-SEQUENCE:'.(int) (FakeCommand::value($options, 'start_number') ?? 0),
        ];
        $type = FakeCommand::value($options, 'hls_playlist_type');

        if (in_array($type, ['vod', 'event'], true)) {
            $lines[] = '#EXT-X-PLAYLIST-TYPE:'.strtoupper($type);
        }

        if ($fragmented) {
            $lines[] = $this->writeInitialization($path, $options, $streams);
        }

        $lines = [...$lines, ...$this->writeSegments($path, $options, $streams, $durations), '#EXT-X-ENDLIST'];

        $this->put($path, implode("\n", $lines)."\n");

        $this->writeStreamInformation($path, $options, $streams, $version);
    }

    /**
     * Write the initialization file of a fragmented MP4 variant and get the playlist line that maps it.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeInitialization(string $path, array $options, array $streams): string
    {
        $name = FakeCommand::value($options, 'hls_fmp4_init_filename') ?? 'init.mp4';
        $start = (float) (FakeCommand::value($options, 'output_ts_offset') ?? 0);

        FakeMedia::write(dirname($path)."/{$name}", $this->metadata($streams, 'mp4', $start));

        return "#EXT-X-MAP:URI=\"{$name}\"";
    }

    /**
     * Write each segment of an HLS variant and get the playlist lines that list them.
     *
     * @param  list<array<string, mixed>>  $streams
     * @param  list<float>  $durations
     * @return list<string>
     */
    protected function writeSegments(string $path, array $options, array $streams, array $durations): array
    {
        $extension = FakeCommand::value($options, 'hls_segment_type') === 'fmp4' ? 'm4s' : 'ts';
        $pattern = FakeCommand::value($options, 'hls_segment_filename')
            ?? Str::beforeLast(basename($path), '.')."%d.{$extension}";
        $first = (int) (FakeCommand::value($options, 'start_number') ?? 0);
        $start = (float) (FakeCommand::value($options, 'output_ts_offset') ?? 0);
        $lines = [];

        foreach ($durations as $index => $duration) {
            $segment = FakeCommand::path(sprintf($pattern, $first + $index), dirname($path));
            $segmentStreams = array_map(fn (array $stream): array => [...$stream, 'duration' => $duration], $streams);

            FakeMedia::write($segment, $this->metadata($segmentStreams, $extension, $start));

            $lines[] = sprintf('#EXTINF:%.6f,', $duration);
            $lines[] = basename($segment);
            $start += $duration;
        }

        return $lines;
    }

    /**
     * Write the single-variant master playlist that FFmpeg writes for the stream information of a variant.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeStreamInformation(string $path, array $options, array $streams, int $version): void
    {
        $master = FakeCommand::value($options, 'master_pl_name');

        if ($master === null) {
            return;
        }

        $this->put(dirname($path)."/{$master}", implode("\n", [
            '#EXTM3U',
            "#EXT-X-VERSION:{$version}",
            '#EXT-X-STREAM-INF:'.$this->streamInformation($streams),
            basename($path),
        ])."\n\n");
    }

    /**
     * Get the bandwidth, resolution and codecs of a variant with the given streams.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function streamInformation(array $streams): string
    {
        $bandwidth = array_sum(array_map($this->bandwidth(...), $streams));
        $video = array_find($streams, fn (array $stream): bool => $stream['type'] === 'video');
        $codecs = collect($streams)
            ->map(fn (array $stream): ?string => self::CODEC_STRINGS[$stream['codec']] ?? null)
            ->filter()
            ->implode(',');
        $attributes = "BANDWIDTH={$bandwidth},AVERAGE-BANDWIDTH={$bandwidth}";

        if ($video !== null) {
            $attributes .= ",RESOLUTION={$video['width']}x{$video['height']}";
        }

        if ($codecs !== '') {
            $attributes .= ",CODECS=\"{$codecs}\"";
        }

        return $attributes;
    }

    /**
     * Get the bits per second of the given stream, from its bitrate or a typical one for its type.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function bandwidth(array $stream): int
    {
        if ($stream['bitrate'] !== null) {
            return $stream['bitrate'];
        }

        return $stream['type'] === 'video' ? 2000000 : 128000;
    }

    /**
     * Split the given duration into segments of the given length, with a shorter last segment.
     *
     * @return non-empty-list<float>
     */
    protected function segmentDurations(float $duration, float $length): array
    {
        $count = max(1, (int) ceil($duration / $length - 1e-6));
        $durations = array_fill(0, $count, $length);
        $durations[$count - 1] = max(0.001, round($duration - ($count - 1) * $length, 6));

        return $durations;
    }

    /**
     * Write the subtitles of a WebVTT output.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeSubtitles(string $path, array $options, array $streams): void
    {
        $this->put($path, "WEBVTT\n\n00:00.000 --> 00:01.000\nFake cue\n");
    }

    /**
     * Write the manifest, initialization file and segments of a single-stream DASH representation.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeDash(string $path, array $options, array $streams): void
    {
        $stream = $streams[0];
        $durations = $this->segmentDurations(
            $stream['duration'],
            (float) (FakeCommand::value($options, 'seg_duration') ?: 5),
        );

        // The package names DASH files itself, as init.mp4 and segment-%08d.m4s from one,
        // so the manifest below and the files written here both use those names.
        foreach ($durations as $index => $duration) {
            $segment = sprintf('%s/segment-%08d.m4s', dirname($path), $index + 1);

            FakeMedia::write($segment, $this->metadata([[...$stream, 'duration' => $duration]], 'm4s'));
        }

        FakeMedia::write(dirname($path).'/init.mp4', $this->metadata([$stream], 'mp4'));

        $this->put($path, $this->manifest($stream, $durations));
    }

    /**
     * Get the manifest FFmpeg writes for a DASH representation of the given stream and segments.
     *
     * @param  array<string, mixed>  $stream
     * @param  list<float>  $durations
     */
    protected function manifest(array $stream, array $durations): string
    {
        $total = sprintf('%.1F', array_sum($durations));
        $longest = sprintf('%.1F', max($durations));
        $representation = $this->representation($stream);
        $timeline = $this->segmentTimeline($durations);

        return <<<XML
            <?xml version="1.0" encoding="utf-8"?>
            <MPD xmlns="urn:mpeg:dash:schema:mpd:2011" profiles="urn:mpeg:dash:profile:isoff-live:2011" type="static"
            	mediaPresentationDuration="PT{$total}S" maxSegmentDuration="PT{$longest}S" minBufferTime="PT{$longest}S">
            	<Period id="0" start="PT0.0S">
            		<AdaptationSet id="0" contentType="{$stream['type']}" startWithSAP="1" segmentAlignment="true">
            			{$representation}
            				<SegmentTemplate timescale="1000" initialization="init.mp4" media="segment-\$Number%08d\$.m4s"
            					startNumber="1">
            					<SegmentTimeline>
            {$timeline}
            					</SegmentTimeline>
            				</SegmentTemplate>
            			</Representation>
            		</AdaptationSet>
            	</Period>
            </MPD>

            XML;
    }

    /**
     * Get the opening tag of the DASH representation of the given stream, with its channel configuration.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function representation(array $stream): string
    {
        $tag = sprintf(
            '<Representation id="0" mimeType="%s/mp4" codecs="%s" bandwidth="%d"',
            $stream['type'],
            self::CODEC_STRINGS[$stream['codec']] ?? $stream['codec'],
            $this->bandwidth($stream),
        );

        if ($stream['type'] === 'video') {
            return "{$tag} width=\"{$stream['width']}\" height=\"{$stream['height']}\" sar=\"1:1\">";
        }

        $channels = '<AudioChannelConfiguration schemeIdUri="urn:mpeg:dash:23003:3:audio_channel_configuration:2011"'
            ." value=\"{$stream['channels']}\" />";

        return "{$tag} audioSamplingRate=\"{$stream['sampleRate']}\">\n\t\t\t\t{$channels}";
    }

    /**
     * Get the segment timeline of the given durations, with repeated durations folded into one entry.
     *
     * @param  list<float>  $durations
     */
    protected function segmentTimeline(array $durations): string
    {
        $segments = [];

        foreach ($durations as $duration) {
            $milliseconds = (int) round($duration * 1000);
            $last = array_key_last($segments);

            if ($last !== null && $segments[$last]['d'] === $milliseconds) {
                $segments[$last]['r']++;

                continue;
            }

            $segments[] = ['d' => $milliseconds, 'r' => 0];
        }

        return collect($segments)->map(function (array $segment, int $index): string {
            $start = $index === 0 ? 't="0" ' : '';
            $repeat = $segment['r'] > 0 ? " r=\"{$segment['r']}\"" : '';

            return "\t\t\t\t\t\t<S {$start}d=\"{$segment['d']}\"{$repeat} />";
        })->implode("\n");
    }

    /**
     * Write one image, or a numbered sequence of images, at the size of the video stream.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writeImages(string $path, array $options, array $streams): void
    {
        $image = $this->image($path, $streams[0]);

        if (! str_contains(basename($path), '%') || FakeCommand::value($options, 'update') === '1') {
            $this->put($path, $image);

            return;
        }

        $count = $this->frameCount($streams[0], FakeCommand::value($options, 'frames:v', 'vframes', 'frames'));
        $first = (int) (FakeCommand::value($options, 'start_number') ?? 1);

        for ($number = $first; $number < $first + $count; $number++) {
            $this->put(sprintf($path, $number), $image);
        }
    }

    /**
     * Get the PNG or JPEG image the given video stream encodes to at the given path.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function image(string $path, array $stream): string
    {
        $width = $stream['width'] ?? 1920;
        $height = $stream['height'] ?? 1080;

        $jpeg = match ($stream['codec']) {
            'mjpeg' => true,
            'png' => false,
            default => in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg'], true),
        };

        return $jpeg ? FakeImage::jpeg($width, $height) : FakeImage::png($width, $height);
    }

    /**
     * Get the number of images FFmpeg writes for the given video stream and frame limit.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function frameCount(array $stream, ?string $frames): int
    {
        if ($frames !== null) {
            return (int) $frames;
        }

        // FFmpeg writes one image per frame, so a sequence sampled by the fps filter gets
        // one image for each interval, and the last partial interval still gets one.
        return max(1, (int) ceil($stream['duration'] * ($stream['frameRate'] ?: 25) - 1e-6));
    }

    /**
     * Write silent signed 16-bit PCM for the duration of the audio stream.
     *
     * @param  list<array<string, mixed>>  $streams
     */
    protected function writePcm(string $path, array $options, array $streams): void
    {
        $stream = $streams[0];
        $bytes = (int) round($stream['duration'] * ($stream['sampleRate'] ?: 48000)) * ($stream['channels'] ?: 1) * 2;
        $file = fopen($path, 'wb');

        // The file is sparse, so even an hour of silence takes no time or space to write.
        ftruncate($file, $bytes);
        fclose($file);
    }

    /**
     * Write the given contents to a path relative to the working directory.
     */
    protected function put(string $path, string $contents): void
    {
        (new Filesystem)->put(FakeCommand::path($path, $this->directory), $contents);
    }
}

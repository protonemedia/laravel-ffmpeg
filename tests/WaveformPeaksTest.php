<?php

namespace ProtoneMedia\LaravelFFMpeg\Tests;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery;
use Orchestra\Testbench\Attributes\RequiresEnv;
use PHPUnit\Framework\Attributes\TestWith;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\PendingWaveformPeaks;

#[RequiresEnv('FFMPEG_9_FFPROBE')]
class WaveformPeaksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->useRealFFMpeg();
        mkdir($this->root.'/disk', 0700);
        config(['filesystems.disks.peaks-fixtures' => ['driver' => 'local', 'root' => $this->root.'/disk']]);
    }

    protected function wav(string $name, array $channels, int $rate = 8000): Media
    {
        $pcm = '';

        foreach (array_keys($channels[0]) as $frame) {
            foreach ($channels as $samples) {
                $pcm .= pack('v', $samples[$frame] & 65535);
            }
        }

        $count = count($channels);
        // A canonical 44 byte header: a 16 byte PCM format chunk followed by the data chunk.
        $bytesPerFrame = $count * 2;
        $header = 'RIFF'.pack('V', 36 + strlen($pcm))
            .'WAVEfmt '.pack('VvvVVvv', 16, 1, $count, $rate, $rate * $bytesPerFrame, $bytesPerFrame, 16)
            .'data'.pack('V', strlen($pcm));
        Storage::disk('peaks-fixtures')->put($name, $header.$pcm);

        return new Media('peaks-fixtures', $name);
    }

    protected function pending(Media $media, int $samples = 4): PendingWaveformPeaks
    {
        return $media->waveformPeaks($samples);
    }

    protected function clean(): void
    {
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_peaks_keep_signed_extrema_per_channel_and_bucket(): void
    {
        $media = $this->wav('asymmetric.wav', [
            [-32768, -1234, -257, -1, 1, 257, 1234, 32767, -256, 256, 128],
            [100, 200, 300, 400, -100, -200, -300, -400, -5, -6, -7],
        ]);

        $original = Storage::disk('peaks-fixtures')->get('asymmetric.wav');
        $peaks = $this->pending($media)->get();

        $this->assertSame([4, 4, 3], $peaks->bucketFrames);
        $this->assertSame(
            [[[-32768, -1], [1, 32767], [-256, 256]], [[100, 400], [-400, -100], [-7, -5]]],
            $peaks->channels,
        );
        $this->assertSame(8000, $peaks->sampleRate);
        $this->assertSame(11, $peaks->frames);
        $this->assertSame(11 / 8000, $peaks->duration());

        $result = $this->pending($media)->save('peaks.json');

        $this->assertSame('waveform-peaks', $result->file()->role);
        $this->assertSame($peaks->toArray(), $result->peaks->toArray());
        $this->assertSame($peaks->toArray(), json_decode(Storage::disk('peaks-fixtures')->get('peaks.json'), true));
        $this->assertCount(1, $result->processes());
        $this->assertSame($original, Storage::disk('peaks-fixtures')->get('asymmetric.wav'));

        $this->clean();
    }

    #[TestWith(['quad'])]
    #[TestWith(['FL+FR+LFE+BC'])]
    public function test_separate_channels_keep_non_default_layouts_without_remixing(string $layout): void
    {
        // Quad and a custom layout differ from FFmpeg's default four-channel layout (4.0).
        $result = Process::run([config('laravel-ffmpeg.ffmpeg.binaries'), '-v', 'error',
            '-f', 'lavfi', '-i', 'aevalsrc=0.1|0.2|0.3|0.4:c='.$layout.':s=8000:d=0.1',
            '-c:a', 'pcm_s16le', Storage::disk('peaks-fixtures')->path('layout.wav')]);

        $this->assertProcessSucceeded($result);

        $peaks = $this->pending(new Media('peaks-fixtures', 'layout.wav'))
            ->buckets(1)
            ->get();

        $this->assertSame(
            [[[3277, 3277]], [[6554, 6554]], [[9830, 9830]], [[13107, 13107]]],
            $peaks->channels,
            $layout,
        );

        $this->clean();
    }

    public function test_mono_is_an_equal_weight_mix_not_a_merge_of_channel_extrema(): void
    {
        $media = $this->wav('stereo.wav', [[1000, -1000, 10000, -10000, 2000], [-1000, 1000, -2000, 2000, -2000]]);

        $peaks = $this->pending($media)
            ->mono()
            ->get();

        $this->assertSame('mono', $peaks->channelMode);
        $this->assertSame(2, $peaks->inputChannels);
        $this->assertSame([[[-4000, 4000], [0, 0]]], $peaks->channels);

        $this->clean();
    }

    public function test_requested_counts_partition_frames_without_padding_or_losing_boundaries(): void
    {
        $media = $this->wav('ramp.wav', [range(1, 11)]);

        $peaks = $this->pending($media)
            ->buckets(3)
            ->get();

        $this->assertSame([4, 4, 3], $peaks->bucketFrames);
        $this->assertSame([[[1, 4], [5, 8], [9, 11]]], $peaks->channels);
        $this->assertNull($peaks->samplesPerBucket);
        $this->assertSame([4 / 8000, 4 / 8000, 3 / 8000], $peaks->toArray()['bucketDurations']);
        $this->assertSame(array_fill(0, 11, 1), $this->pending($media)->buckets(100)->get()->bucketFrames);

        $this->clean();
    }

    public function test_read_chunk_boundaries_keep_channels_aligned(): void
    {
        $media = $this->wav('chunks.wav', [range(1, 4101), range(-4101, -1)]);

        $peaks = $this->pending($media, 2050)->get();

        $this->assertSame([2050, 2050, 1], $peaks->bucketFrames);
        $this->assertSame(
            [[[1, 2050], [2051, 4100], [4101, 4101]], [[-4101, -2052], [-2051, -2], [-1, -1]]],
            $peaks->channels,
        );

        $this->clean();
    }

    public function test_silent_chunks_keep_the_extrema_of_their_bucket(): void
    {
        $silence = array_fill(0, 12045, 0);
        $media = $this->wav('silence.wav', [
            [-7, 5, ...$silence, -3],
            [9, -2, ...$silence, 4],
        ]);

        $peaks = $this->pending($media, 5000)->get();

        $this->assertSame([5000, 5000, 2048], $peaks->bucketFrames);
        $this->assertSame(
            [[[-7, 5], [0, 0], [-3, 0]], [[-2, 9], [0, 0], [0, 4]]],
            $peaks->channels,
        );

        $this->clean();
    }

    public function test_filters_describe_the_decoded_output(): void
    {
        $media = $this->wav('ramp.wav', [range(100, 110)]);

        $silent = $this->pending($media)
            ->audioFilter('volume=0')
            ->get();

        $this->assertSame([[[0, 0], [0, 0], [0, 0]]], $silent->channels);

        $this->clean();
    }

    public function test_accurate_clips_describe_only_the_clipped_frames(): void
    {
        $media = $this->wav('ramp.wav', [range(100, 110)]);

        $clip = $this->pending($media)
            ->audioFilter('volume=2:precision=fixed')
            ->clip(2 / 8000, duration: 6 / 8000)
            ->get();

        $this->assertSame(6, $clip->frames);
        $this->assertSame([4, 2], $clip->bucketFrames);
        $this->assertSame([[[204, 210], [212, 214]]], $clip->channels);

        $this->clean();
    }

    public function test_a_clip_past_the_end_has_no_frames(): void
    {
        $media = $this->wav('ramp.wav', [range(100, 110)]);

        $empty = $this->pending($media)
            ->clip(1.0, duration: 1.0)
            ->get();

        $this->assertSame(0, $empty->frames);
        $this->assertSame([[]], $empty->channels);

        $this->clean();
    }

    public function test_the_selected_audio_track_is_decoded(): void
    {
        $this->wav('first.wav', [[100, 200, 300, 400, 500]]);
        $this->wav('second.wav', [[-500, -400, -300, -200, -100]], 16000);

        $process = Process::run([config('laravel-ffmpeg.ffmpeg.binaries'), '-v', 'error',
            '-i', $this->root.'/disk/first.wav', '-i', $this->root.'/disk/second.wav', '-map', '0:a', '-map', '1:a',
            '-c:a', 'pcm_s16le', $this->root.'/disk/tracks.nut']);

        $this->assertProcessSucceeded($process);

        $peaks = $this->pending(new Media('peaks-fixtures', 'tracks.nut'))
            ->audioTrack(1)
            ->get();

        $this->assertSame(1, $peaks->audioTrack);
        $this->assertSame(16000, $peaks->sampleRate);
        $this->assertSame(5 / 16000, $peaks->duration());
        $this->assertSame([[[-500, -200], [-100, -100]]], $peaks->channels);

        $this->clean();
    }

    public function test_a_missing_audio_track_fails_cleanly(): void
    {
        $first = $this->wav('first.wav', [[100, 200, 300, 400, 500]]);

        $this->assertThrows(
            fn () => $this->pending($first)->audioTrack(1)->get(),
            fn (MediaException $exception) => $exception->category === 'mapping',
        );

        $this->clean();
    }

    public function test_a_failed_publication_closes_its_stream(): void
    {
        $media = $this->wav('source.wav', [[-10, 20, -30, 40]]);

        $disk = Mockery::mock(Filesystem::class);
        $publishedStream = null;
        $disk->shouldReceive('put')
            ->once()
            ->with('peaks.json', Mockery::on(function ($stream) use (&$publishedStream) {
                $publishedStream = $stream;

                return is_resource($stream)
                    && json_decode(stream_get_contents($stream), true)['channels'] === [[[-30, 40]]];
            }), [])
            ->andReturn(false);

        $this->assertThrows(
            fn () => $this->pending($media)->toDisk($disk)->save('peaks.json'),
            fn (MediaException $exception) => $exception->phase === 'publication'
                && $exception->category === 'transfer',
        );
        $this->assertNotNull($publishedStream);
        $this->assertFalse(is_resource($publishedStream));

        $this->clean();
    }

    public function test_keyframe_clips_are_rejected_before_io(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('accurate clips');

        (new Media('peaks-fixtures', 'missing.wav'))
            ->waveformPeaks()
            ->clip(1, duration: 1, seek: 'keyframe')
            ->inspect();
    }

    public function test_aggregate_memory_is_bounded(): void
    {
        $media = $this->wav('long.wav', [array_fill(0, 100001, 1)]);

        $this->assertThrows(
            fn () => $this->pending($media, 1)->get(),
            fn (MediaException $exception) => $exception->category === 'output_limit',
        );
        $this->assertSame([[[1, 1], [1, 1]]], $this->pending($media)->buckets(2)->get()->channels);

        $this->clean();
    }

    public function test_filter_failures_clean_up(): void
    {
        $media = $this->wav('long.wav', [array_fill(0, 100001, 1)]);

        $this->assertThrows(
            fn () => $this->pending($media)->audioFilter('not_a_real_audio_filter')->get(),
            fn (MediaException $exception) => $exception->phase === 'encoding',
        );

        $this->clean();
    }
}

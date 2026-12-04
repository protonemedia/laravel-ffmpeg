<?php

namespace ProtoneMedia\LaravelFFMpeg\Tests;

use Closure;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use ProtoneMedia\LaravelFFMpeg\HlsVariant;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

class FakeContractTest extends TestCase
{
    /**
     * Put the 2.3-second source on a fresh local disk and get its media.
     */
    protected function source(): Media
    {
        $ffmpeg = $this->useRealFFMpeg();
        $fixture = $this->fixturePath('source.mkv');

        if (! is_file($fixture)) {
            Process::run([
                $ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=160x96:rate=20:duration=2.3',
                '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=2.3',
                '-map', '0:v', '-map', '1:a', '-c:v', 'libx264', '-threads', '1', '-c:a', 'aac', $fixture,
            ])->throw();
        }

        Storage::fake('local');
        Storage::put('source.mkv', file_get_contents($fixture));

        return FFMpeg::open('source.mkv');
    }

    /**
     * Get the path and role of every file the given result published.
     */
    protected function files(mixed $result): array
    {
        return $result->files()->map(fn ($file) => [$file->path, $file->role])->all();
    }

    /**
     * Get every builder that publishes a layout of its own.
     */
    public static function builderProvider(): array
    {
        return [
            'export' => [fn (Media $media) => $media->export()->save('out.mp4')],
            'frame' => [fn (Media $media) => $media->frame(1)->save('poster.jpg')],
            'frames' => [fn (Media $media) => $media->frames(every: 0.5)->save('thumbs/%d.png')],
            'storyboard' => [
                fn (Media $media) => $media->storyboard(every: 0.5, columns: 2, rows: 2)
                    ->vtt('storyboard.vtt')
                    ->save('sheets/%d.jpg'),
            ],
            'gif' => [fn (Media $media) => $media->gif(width: 80)->save('preview.gif')],
            'waveform' => [fn (Media $media) => $media->waveform()->save('waveform.png')],
            'waveform peaks' => [fn (Media $media) => $media->waveformPeaks()->save('peaks.json')],
            'loudness' => [fn (Media $media) => $media->normalizeLoudness()->save('loud.m4a')],
            'hls' => [
                fn (Media $media) => $media->hls(0.7)
                    ->variant('low', fn (HlsVariant $variant) => $variant->resize(width: 80)->video(bitrate: '120k'))
                    ->variant('high', fn (HlsVariant $variant) => $variant->video(bitrate: '300k'))
                    ->save('hls/master.m3u8'),
            ],
            'fragmented hls' => [
                fn (Media $media) => $media->hls(0.7)
                    ->fmp4()
                    ->variant('high', fn (HlsVariant $variant) => $variant->video(bitrate: '300k'))
                    ->save('fmp4/master.m3u8'),
            ],
            'dash' => [
                fn (Media $media) => $media->dash(0.7)
                    ->adaptationSet('video', 'video')
                    ->adaptationSet('audio', 'audio')
                    ->representation('video', 'video', fn ($representation) => $representation->map('0:v:0'))
                    ->representation('audio', 'audio', fn ($representation) => $representation->map('0:a:0'))
                    ->sharedHls()
                    ->save('dash/manifest.mpd'),
            ],
        ];
    }

    #[DataProvider('builderProvider')]
    public function test_the_fake_publishes_the_same_files_as_ffmpeg(Closure $save): void
    {
        $real = $save($this->source());
        $metadata = FFMpeg::open('source.mkv')->probe()->toArray();
        $source = $this->source();

        FFMpeg::fake(['source.mkv' => FFMpeg::metadata($metadata)]);

        $this->assertSame($this->files($real), $this->files($save($source)));
    }
}

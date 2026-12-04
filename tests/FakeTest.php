<?php

namespace ProtoneMedia\LaravelFFMpeg\Tests;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use ProtoneMedia\LaravelFFMpeg\Events\ExportFailed;
use ProtoneMedia\LaravelFFMpeg\Events\QueuedExportCompleted;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\HlsVariant;
use ProtoneMedia\LaravelFFMpeg\Http\HlsPresentation;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\PendingFrame;
use ProtoneMedia\LaravelFFMpeg\PendingHlsExport;
use ProtoneMedia\LaravelFFMpeg\PendingLiveHls;
use ProtoneMedia\LaravelFFMpeg\Progress;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Support\Hls;
use ProtoneMedia\LaravelFFMpeg\Testing\RecordedExport;
use ProtoneMedia\LaravelFFMpeg\Watermark;
use RuntimeException;

class FakeTest extends TestCase
{
    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // The binaries do not exist, so any process the fake fails to answer fails the test.
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'laravel-ffmpeg.ffmpeg.binaries' => $this->root.'/missing/ffmpeg',
            'laravel-ffmpeg.ffprobe.binaries' => $this->root.'/missing/ffprobe',
        ]);

        Storage::fake('local');
        Storage::put('uploads/intro.mp4', 'video');
    }

    /**
     * Get the path of the given file on the local disk.
     */
    protected function path(string $file): string
    {
        return Storage::disk('local')->path($file);
    }

    /**
     * Get the lines of the given text file on the local disk.
     *
     * @return list<string>
     */
    protected function lines(string $file): array
    {
        return explode("\n", trim(Storage::get($file)));
    }

    /**
     * Get an HLS export of the intro with a 360p and a 720p variant.
     */
    protected function hls(float $segmentDuration = 4): PendingHlsExport
    {
        return FFMpeg::open('uploads/intro.mp4')
            ->hls($segmentDuration)
            ->variant('360p', fn (HlsVariant $variant) => $variant->resize(640, 360)->video(bitrate: '800k'))
            ->variant('720p', fn (HlsVariant $variant) => $variant->resize(1280, 720)->video(bitrate: '2500k'));
    }

    public function test_probing_reads_the_described_metadata(): void
    {
        FFMpeg::fake([
            'uploads/*.mp4' => FFMpeg::video(duration: 754.2, width: 1080, height: 1920, codec: 'hevc'),
        ]);

        $metadata = FFMpeg::open('uploads/intro.mp4')->probe();

        $this->assertSame(754.2, $metadata->duration());
        $this->assertSame(1080, $metadata->video()->width());
        $this->assertSame(1920, $metadata->video()->height());
        $this->assertSame('hevc', $metadata->video()->codec());
        $this->assertSame(2, $metadata->audio()->channels());
    }

    public function test_undescribed_inputs_are_described_by_their_contents_or_extension(): void
    {
        Storage::put('music/song.mp3', 'audio');
        Storage::put('logos/logo.png', UploadedFile::fake()->image('logo.png', 400, 120)->getContent());
        Storage::put('captions/en.srt', "1\n00:00:00,000 --> 00:00:01,000\nHello\n");
        Storage::put('logos/placeholder.jpg', 'image');

        FFMpeg::fake();

        $video = FFMpeg::open('uploads/intro.mp4')->probe();
        $song = FFMpeg::open('music/song.mp3')->probe();
        $logo = FFMpeg::open('logos/logo.png')->probe();
        $captions = FFMpeg::open('captions/en.srt')->probe();
        $placeholder = FFMpeg::open('logos/placeholder.jpg');

        FFMpeg::open('uploads/intro.mp4')->export()->watermark($placeholder)->save('watermarked.mp4');

        $this->assertSame(10.0, $video->duration());
        $this->assertSame(1920, $video->video()->width());
        $this->assertTrue($video->hasAudio());
        $this->assertFalse($song->hasVideo());
        $this->assertSame('mp3', $song->audio()->codec());
        $this->assertSame(400, $logo->video()->width());
        $this->assertSame(120, $logo->video()->height());
        $this->assertSame('subtitle', $captions->streams()->first()->get('codec_type'));
        $this->assertSame('mjpeg', $placeholder->probe()->video()->codec());
        Storage::assertExists('watermarked.mp4');
    }

    public function test_uploaded_files_match_by_their_original_name_and_urls_by_their_url(): void
    {
        FFMpeg::fake([
            'intro.mov' => FFMpeg::video(duration: 42),
            'https://cdn.example.com/*' => FFMpeg::audio(duration: 3600),
        ]);

        $upload = FFMpeg::open(UploadedFile::fake()->create('intro.mov', 64, 'video/quicktime'))->probe();
        $remote = FFMpeg::openUrl('https://cdn.example.com/podcast.mp3?token=secret')->probe();

        $this->assertSame(42.0, $upload->duration());
        $this->assertSame(3600.0, $remote->duration());
        $this->assertFalse($remote->hasVideo());
    }

    public function test_rtsp_snapshots_capture_the_camera_matching_their_url(): void
    {
        FFMpeg::fake([
            'rtsp://*@garage.local/*' => FFMpeg::video(width: 640, height: 480),
            'rtsp://*@porch.local/*' => FFMpeg::failure(),
        ]);

        FFMpeg::openRtsp('rtsp://admin:secret@garage.local/stream')->frame()->save('garage.jpg');

        $this->assertSame([640, 480], array_slice(getimagesize($this->path('garage.jpg')), 0, 2));
        $this->assertThrows(
            fn () => FFMpeg::openRtsp('rtsp://admin:secret@porch.local/stream')->frame()->save('porch.jpg'),
            fn (MediaException $exception) => $exception->phase === 'staging' && $exception->category === 'capture',
        );
    }

    public function test_later_fake_calls_take_precedence_over_earlier_patterns(): void
    {
        Storage::put('uploads/outro.mp4', 'video');

        FFMpeg::fake(['uploads/*.mp4' => FFMpeg::video(duration: 5)]);
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 30)]);

        $this->assertSame(30.0, FFMpeg::open('uploads/intro.mp4')->probe()->duration());
        $this->assertSame(5.0, FFMpeg::open('uploads/outro.mp4')->probe()->duration());

        FFMpeg::fake(['uploads/*.mp4' => FFMpeg::video(duration: 8)]);

        $this->assertSame(8.0, FFMpeg::open('uploads/intro.mp4')->probe()->duration());
        $this->assertSame(8.0, FFMpeg::open('uploads/outro.mp4')->probe()->duration());
    }

    public function test_inputs_must_exist_on_their_disk(): void
    {
        FFMpeg::fake(['uploads/*.mp4' => FFMpeg::video()]);

        $this->assertThrows(
            fn () => FFMpeg::open('uploads/missing.mp4')->probe(),
            fn (MediaException $exception) => $exception->phase === 'staging',
        );
    }

    public function test_probing_failures_behave_like_a_corrupt_upload(): void
    {
        Storage::put('uploads/broken.mp4', 'broken');

        FFMpeg::fake(['uploads/broken.mp4' => FFMpeg::failure()]);

        $this->assertFalse(FFMpeg::open('uploads/broken.mp4')->isValid());
        $this->assertThrows(
            fn () => FFMpeg::open('uploads/broken.mp4')->export()->save('broken.mp4'),
            fn (MediaException $exception) => $exception->phase === 'probing' && $exception->category === 'input',
        );
        FFMpeg::assertNothingSaved();
    }

    public function test_encoding_failures_probe_successfully_and_fail_the_export(): void
    {
        Event::fake([ExportFailed::class]);

        FFMpeg::fake([
            'uploads/intro.mp4' => FFMpeg::failure(phase: 'encoding', category: 'signal', diagnostics: 'Killed'),
        ]);

        $this->assertTrue(FFMpeg::open('uploads/intro.mp4')->isValid());
        $this->assertThrows(
            fn () => FFMpeg::open('uploads/intro.mp4')->export()->save('intro.mp4'),
            fn (MediaException $exception) => $exception->phase === 'encoding'
                && $exception->category === 'signal'
                && $exception->diagnostics === 'Killed',
        );
        Event::assertDispatched(ExportFailed::class, fn (ExportFailed $event) => $event->phase === 'encoding');
        Storage::assertMissing('intro.mp4');
    }

    public function test_exports_publish_placeholders_that_reopen_with_the_encoded_streams(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 30)]);

        FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->resize(1280, 720)
            ->clip(start: 5, duration: 12.5)
            ->save('videos/720p.webm');

        $metadata = FFMpeg::open('videos/720p.webm')->probe();

        $this->assertSame(12.5, $metadata->duration());
        $this->assertSame(1280, $metadata->video()->width());
        $this->assertSame(720, $metadata->video()->height());
        $this->assertSame('vp9', $metadata->video()->codec());
        $this->assertSame('opus', $metadata->audio()->codec());
    }

    public function test_odd_dimensions_fail_like_libx264(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(width: 1919)]);

        $this->assertThrows(
            fn () => FFMpeg::open('uploads/intro.mp4')->export()->video(codec: 'libx264')->save('odd.mp4'),
            fn (MediaException $exception) => $exception->category === 'dimensions'
                && $exception->getMessage() === 'The output dimensions [1919x1080] must be even for libx264.',
        );
    }

    public function test_subtitle_tracks_extract_as_webvtt(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::metadata([
            'format' => ['duration' => '10.000000'],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080],
                ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text', 'tags' => ['language' => 'eng']],
            ],
        ])]);

        FFMpeg::open('uploads/intro.mp4')->export()->map('0:s:0')->outputOptions(['-c:s', 'webvtt'])->save('en.vtt');

        $this->assertStringStartsWith("WEBVTT\n", Storage::get('en.vtt'));
    }

    /**
     * Get every builder with the files it publishes from the ten-second intro.
     */
    public static function builderProvider(): array
    {
        return [
            'export' => [
                fn (Media $media) => $media->export()->save('out.mp4'),
                ['out.mp4'],
            ],
            'frame' => [
                fn (Media $media) => $media->frame(5)->save('poster.jpg'),
                ['poster.jpg'],
            ],
            'frames' => [
                fn (Media $media) => $media->frames(every: 2)->save('thumbs/%d.png'),
                ['thumbs/1.png', 'thumbs/2.png', 'thumbs/3.png', 'thumbs/4.png', 'thumbs/5.png'],
            ],
            'storyboard' => [
                fn (Media $media) => $media->storyboard(every: 1, columns: 3, rows: 2)
                    ->vtt('storyboard.vtt')
                    ->save('sheets/%d.jpg'),
                ['sheets/1.jpg', 'sheets/2.jpg', 'storyboard.vtt'],
            ],
            'gif' => [
                fn (Media $media) => $media->gif()->save('preview.gif'),
                ['preview.gif'],
            ],
            'speed' => [
                fn (Media $media) => $media->speed(2)->save('fast.mp4'),
                ['fast.mp4'],
            ],
            'waveform' => [
                fn (Media $media) => $media->waveform()->save('waveform.png'),
                ['waveform.png'],
            ],
            'waveform peaks' => [
                fn (Media $media) => $media->waveformPeaks()->save('peaks.json'),
                ['peaks.json'],
            ],
            'loudness' => [
                fn (Media $media) => $media->normalizeLoudness()->save('loud.m4a'),
                ['loud.m4a'],
            ],
            'background music' => [
                fn (Media $media) => $media->backgroundMusic(FFMpeg::open('uploads/intro.mp4'))->save('music.mp4'),
                ['music.mp4'],
            ],
            'concat' => [
                fn (Media $media) => $media->concat(FFMpeg::open('uploads/intro.mp4'))->export()->save('twice.mp4'),
                ['twice.mp4'],
            ],
            'hls' => [
                fn (Media $media) => $media->hls(4)
                    ->variant('720p', fn (HlsVariant $variant) => $variant->video(bitrate: '2500k'))
                    ->save('hls/master.m3u8'),
                [
                    'hls/720p/segment-00000000.ts', 'hls/720p/segment-00000001.ts',
                    'hls/720p/segment-00000002.ts', 'hls/720p/index.m3u8', 'hls/master.m3u8',
                ],
            ],
            'dash' => [
                fn (Media $media) => $media->dash(5)
                    ->adaptationSet('video', 'video')
                    ->representation('720p', 'video', fn ($representation) => $representation->map('0:v:0'))
                    ->save('dash/manifest.mpd'),
                [
                    'dash/720p/init.mp4', 'dash/720p/segment-00000001.m4s', 'dash/720p/segment-00000002.m4s',
                    'dash/manifest.mpd',
                ],
            ],
        ];
    }

    #[DataProvider('builderProvider')]
    public function test_every_builder_publishes_its_files_without_binaries(Closure $save, array $files): void
    {
        FFMpeg::fake();

        $result = $save(FFMpeg::open('uploads/intro.mp4'));

        $this->assertSame($files, $result->files()->pluck('path')->all());

        foreach ($files as $file) {
            Storage::assertExists($file);
        }

        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_images_decode_at_the_simulated_size(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(width: 1280, height: 720)]);

        FFMpeg::open('uploads/intro.mp4')->frame(5)->save('poster.jpg');
        FFMpeg::open('uploads/intro.mp4')->frames(count: 2)->resize(width: 320)->save('thumbs/%d.png');
        FFMpeg::open('uploads/intro.mp4')->waveform(width: 800, height: 100)->save('waveform.png');

        $this->assertSame([1280, 720, IMAGETYPE_JPEG], array_slice(getimagesize($this->path('poster.jpg')), 0, 3));
        $this->assertSame([320, 180, IMAGETYPE_PNG], array_slice(getimagesize($this->path('thumbs/2.png')), 0, 3));
        $this->assertSame([800, 100, IMAGETYPE_PNG], array_slice(getimagesize($this->path('waveform.png')), 0, 3));
    }

    public function test_hls_playlists_list_one_segment_per_interval(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 10)]);

        $this->hls(segmentDuration: 4)->save('videos/1/master.m3u8');

        $this->assertSame(
            ['#EXTINF:4.000000,', '#EXTINF:4.000000,', '#EXTINF:2.000000,'],
            array_values(preg_grep('/^#EXTINF/', $this->lines('videos/1/720p/index.m3u8'))),
        );
        $this->assertStringContainsString('RESOLUTION=640x360', Storage::get('videos/1/master.m3u8'));
        $this->assertStringContainsString('RESOLUTION=1280x720', Storage::get('videos/1/master.m3u8'));
        Storage::assertExists('videos/1/360p/segment-00000002.ts');
        Storage::assertMissing('videos/1/360p/segment-00000003.ts');
    }

    public function test_hls_presentations_play_through_the_playback_routes(): void
    {
        FFMpeg::fake();

        $result = $this->hls()->save('videos/1/master.m3u8');
        $playback = FFMpeg::saved('videos/1/master.m3u8')->sole()->result->playback()->toArray();

        $this->assertSame($result->playback()->toArray(), $playback);

        Hls::define('video', resolve: fn () => HlsPresentation::fromArray($playback), authorize: fn () => true);
        Hls::routes('/videos/{video}/hls', name: 'videos.hls', playback: 'video');

        $this->actingAs(new GenericUser(['id' => 1]));
        preg_match_all('~https?://\S+~', $this->get(Hls::url('videos.hls', ['video' => 1]))->getContent(), $master);
        preg_match_all('~https?://\S+~', $this->get($master[0][0])->assertOk()->getContent(), $variant);

        $this->get($variant[0][0])->assertOk();
    }

    public function test_analysis_results_have_fixed_values(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 2.5)]);

        $media = FFMpeg::open('uploads/intro.mp4');
        $loudness = $media->normalizeLoudness(integrated: -16)->save('loud.m4a');
        $peaks = $media->waveformPeaks()->save('peaks.json');

        $this->assertStringContainsString('mean_volume: -20.0 dB', $media->analyze()->diagnostics);
        $this->assertSame(-20.0, $loudness->measurement->inputIntegrated);
        $this->assertSame(-16.0, $loudness->normalization->outputIntegrated);
        $this->assertSame(2.5, $peaks->peaks->duration());
        $this->assertSame(48000, FFMpeg::open('loud.m4a')->probe()->audio()->sampleRate());
        $this->assertSame($loudness, FFMpeg::saved('loud.m4a')->sole()->result);
        $this->assertSame($peaks, FFMpeg::saved('peaks.json')->sole()->result);
    }

    public function test_progress_is_reported_at_the_start_middle_and_end_of_encoding(): void
    {
        FFMpeg::fake();

        $percentages = [];

        FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->onProgress(function (Progress $progress) use (&$percentages) {
                if ($progress->isEncoding()) {
                    $percentages[] = $progress->percentage;
                }
            })
            ->save('out.mp4');

        $this->assertSame([0.0, 50.0, 100.0], array_values(array_filter($percentages, fn ($value) => $value !== null)));
    }

    public function test_saved_exports_are_asserted_by_path_properties_or_callback(): void
    {
        FFMpeg::fake();

        FFMpeg::open('uploads/intro.mp4')->frame(5)->save('posters/1.jpg');

        FFMpeg::assertSaved('posters/*.jpg');
        FFMpeg::assertSaved(['disk' => 'local', 'path' => 'posters/1.jpg']);
        FFMpeg::assertSaved(fn (RecordedExport $export) => $export->is(PendingFrame::class)
            && $export->hasOption('-ss', 5)
            && $export->inputs === [['disk' => 'local', 'path' => 'uploads/intro.mp4']]);
        FFMpeg::assertSavedTimes('posters/*', 1);
        FFMpeg::assertNotSaved('posters/2.jpg');
        FFMpeg::assertNotSaved(fn (RecordedExport $export) => $export->hasOption('-ss', 6));
        FFMpeg::assertNothingQueued();
    }

    public function test_recorded_exports_match_the_builder_that_compiles_the_same_command(): void
    {
        FFMpeg::fake();

        FFMpeg::open('uploads/intro.mp4')->export()->video(codec: 'libx264', crf: 23)->save('out.mp4');

        $export = FFMpeg::saved()->sole();

        $same = FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->video(codec: 'libx264', crf: 23);
        $different = FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->video(codec: 'libx264', crf: 24);

        $this->assertTrue($export->matches($same));
        $this->assertFalse($export->matches($different));
    }

    public function test_variants_expose_the_options_of_their_own_output(): void
    {
        FFMpeg::fake();

        $this->hls()->save('videos/1/master.m3u8');

        $export = FFMpeg::saved()->sole();

        $this->assertSame(['360p', '720p'], $export->variants);
        $this->assertTrue($export->variant('720p')->hasOption('-b:v', '2500k'));
        $this->assertFalse($export->variant('360p')->hasOption('-b:v', '2500k'));
        $this->assertSame('videos/1/master.m3u8', $export->path);
        $this->assertContains('videos/1/720p/segment-00000000.ts', $export->paths);
    }

    public function test_queued_exports_are_recorded_and_run_on_the_sync_queue(): void
    {
        Event::fake([QueuedExportCompleted::class]);

        FFMpeg::fake();

        $this->hls()->queued(queue: 'media')->save('videos/1/master.m3u8');

        FFMpeg::assertQueued(['path' => 'videos/1/master.m3u8', 'queue' => 'media', 'queued' => true]);
        FFMpeg::assertSaved('videos/1/master.m3u8');
        Event::assertDispatched(QueuedExportCompleted::class);
        Storage::assertExists('videos/1/master.m3u8');
    }

    public function test_queue_fake_stops_queued_exports_but_keeps_the_record(): void
    {
        Queue::fake();

        FFMpeg::fake();

        $this->hls()->queued()->save('videos/1/master.m3u8');
        $this->hls()
            ->queued(queue: 'media')
            ->configureJob(fn ($job) => $job->onQueue('priority'))
            ->save('videos/2/master.m3u8');

        FFMpeg::assertQueued('videos/1/master.m3u8');
        FFMpeg::assertQueued(['path' => 'videos/2/master.m3u8', 'queue' => 'priority']);
        FFMpeg::assertNothingSaved();
        Storage::assertMissing('videos/1/master.m3u8');
    }

    public function test_a_failed_saved_assertion_suggests_the_queued_assertion(): void
    {
        Queue::fake();

        FFMpeg::fake();

        $this->hls()->queued()->save('videos/1/master.m3u8');

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessage('Did you mean to use assertQueued() instead?');

        FFMpeg::assertSaved('videos/1/master.m3u8');
    }

    /**
     * Create the job batches table that parallel HLS exports need.
     */
    protected function createBatchTable(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'queue.batching' => ['database' => 'sqlite', 'table' => 'job_batches'],
        ]);
        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    public function test_parallel_hls_exports_record_the_merged_master(): void
    {
        $this->createBatchTable();

        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 120)]);

        $this->hls()->queued(parallel: true)->save('videos/1/master.m3u8');

        FFMpeg::assertQueued(['path' => 'videos/1/master.m3u8', 'parallel' => true]);
        FFMpeg::assertSavedTimes('*', 1);
        FFMpeg::assertSaved('videos/1/master.m3u8');
    }

    public function test_parallel_hls_exports_fail_when_their_master_playlist_fails(): void
    {
        $this->createBatchTable();

        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 120)])
            ->failSaving('videos/1/master.m3u8', category: 'signal');

        $this->assertThrows(
            fn () => $this->hls()->queued(parallel: true)->save('videos/1/master.m3u8'),
            fn (MediaException $exception) => $exception->category === 'signal',
        );
        FFMpeg::assertNotSaved('videos/1/master.m3u8');
    }

    public function test_exports_saving_to_a_failing_path_fail_while_other_exports_succeed(): void
    {
        Event::fake([ExportFailed::class]);

        FFMpeg::fake()->failSaving('videos/*/hls/*', category: 'signal', diagnostics: 'Killed');

        FFMpeg::open('uploads/intro.mp4')->frame(5)->save('videos/1/poster.jpg');

        $this->assertThrows(
            fn () => $this->hls()->save('videos/1/hls/master.m3u8'),
            fn (MediaException $exception) => $exception->phase === 'encoding'
                && $exception->category === 'signal'
                && $exception->diagnostics === 'Killed',
        );
        FFMpeg::assertSaved('videos/1/poster.jpg');
        FFMpeg::assertNotSaved('videos/1/hls/*');
        Event::assertDispatched(ExportFailed::class, fn (ExportFailed $event) => $event->phase === 'encoding');
    }

    public function test_jobs_built_for_a_chain_are_recorded_as_queued(): void
    {
        Bus::fake();

        FFMpeg::fake();

        $job = $this->hls()->queued(queue: 'media')->job('videos/1/master.m3u8');
        FFMpeg::open('uploads/intro.mp4')->export()->queued()->save('videos/1/download.mp4');

        Bus::chain([$job])->dispatch();

        FFMpeg::assertQueuedTimes(['path' => 'videos/1/master.m3u8', 'queue' => 'media'], 1);
        FFMpeg::assertQueuedTimes('videos/1/download.mp4', 1);
        $this->assertTrue(FFMpeg::queued('videos/1/master.m3u8')->sole()->variant('720p')->hasOption('-b:v', '2500k'));
        FFMpeg::assertNothingSaved();
    }

    public function test_fake_uploads_carry_their_media_into_every_stored_copy(): void
    {
        FFMpeg::fake();

        $upload = FFMpeg::audio(duration: 3600, channels: 1)->upload('episode.wav');
        $stored = $upload->store('episodes');

        $this->assertSame('audio/wav', $upload->getMimeType());
        $this->assertSame('video/mp4', FFMpeg::video()->upload('intro.mp4')->getMimeType());
        $this->assertSame('video/ogg', FFMpeg::video()->upload('intro.ogg')->getMimeType());
        $this->assertSame('audio/ogg', FFMpeg::audio()->upload('episode.ogg')->getMimeType());
        $this->assertSame('image/png', FFMpeg::image()->upload('logo.png')->getMimeType());
        $this->assertTrue(validator(
            ['logo' => FFMpeg::image(width: 640, height: 360)->upload('logo.png')],
            ['logo' => 'image|dimensions:width=640,height=360'],
        )->passes());
        $this->assertSame(3600.0, FFMpeg::open($upload)->probe()->duration());
        $this->assertSame(1, FFMpeg::open($stored)->probe()->audio()->channels());
        $this->assertFalse(FFMpeg::open(FFMpeg::failure()->upload('broken.mov')->store('videos'))->isValid());
    }

    public function test_stray_inputs_throw_when_prevented(): void
    {
        Storage::put('uploads/outro.mp4', 'video');
        Storage::put('logos/logo.png', UploadedFile::fake()->image('logo.png', 400, 120)->getContent());

        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video()])->preventStrayMedia();

        FFMpeg::open('uploads/intro.mp4')->export()->save('videos/intro.mp4');

        $this->assertSame(10.0, FFMpeg::open('videos/intro.mp4')->probe()->duration());
        $this->assertSame(400, FFMpeg::open('logos/logo.png')->probe()->video()->width());
        $this->assertSame(10.0, FFMpeg::open(FFMpeg::video()->upload('clip.mp4'))->probe()->duration());
        $this->assertThrows(
            fn () => FFMpeg::open('uploads/outro.mp4')->probe(),
            RuntimeException::class,
            'Attempted to read [uploads/outro.mp4] on the [local] disk without a matching fake input.',
        );
    }

    public function test_still_and_edited_watermark_images_are_recorded_by_their_path(): void
    {
        Storage::put('logos/logo.png', UploadedFile::fake()->image('logo.png', 400, 120)->getContent());

        FFMpeg::fake();

        FFMpeg::open('logos/logo.png')->still(duration: 5)->save('videos/title.mp4');
        FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->watermark(FFMpeg::open('logos/logo.png'), fn (Watermark $watermark) => $watermark->grayscale())
            ->save('videos/branded.mp4');

        $logo = ['disk' => 'local', 'path' => 'logos/logo.png'];

        $this->assertSame([$logo], FFMpeg::saved('videos/title.mp4')->sole()->inputs);
        $this->assertSame($logo, FFMpeg::saved('videos/branded.mp4')->sole()->inputs[1]);
    }

    public function test_stream_tags_and_dispositions_reach_the_output(): void
    {
        FFMpeg::fake([
            'uploads/intro.mp4' => FFMpeg::metadata([
                'format' => ['duration' => '10.000000'],
                'streams' => [
                    ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 640, 'height' => 360],
                    ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac'],
                    ['index' => 2, 'codec_type' => 'audio', 'codec_name' => 'aac'],
                    ['index' => 3, 'codec_type' => 'video', 'codec_name' => 'png', 'width' => 300, 'height' => 300,
                        'disposition' => ['attached_pic' => 1]],
                ],
            ]),
        ]);

        FFMpeg::open('uploads/intro.mp4')
            ->export()
            ->map('0:V:0')
            ->map('0:a')
            ->map('0:v:1')
            ->video('copy')
            ->audio('copy')
            ->streamMetadata('a:0', 'language', 'eng')
            ->streamMetadata(2, 'language', 'fra')
            ->disposition('a:1', ['dub'])
            ->save('videos/dubbed.mkv');

        $probe = FFMpeg::open('videos/dubbed.mkv')->probe();
        [$original, $dub] = $probe->audioStreams()->values()->all();

        $this->assertSame(['eng', 'fra'], [$original->language(), $dub->language()]);
        $this->assertSame([true, false], [$original->isDefault(), $dub->isDefault()]);
        $this->assertSame(1, $dub->get('disposition')['dub']);
        $this->assertCount(1, $probe->coverArt());
        $this->assertCount(1, $probe->videoStreams());
    }

    public function test_outputs_inherit_the_tags_dispositions_and_rotation_of_their_inputs(): void
    {
        Storage::put('uploads/phone.mp4', 'video');

        FFMpeg::fake([
            'uploads/phone.mp4' => FFMpeg::metadata([
                'format' => ['duration' => '10.000000', 'tags' => ['title' => 'Holiday']],
                'streams' => [
                    ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080,
                        'side_data_list' => [['side_data_type' => 'Display Matrix', 'rotation' => 90]]],
                    ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac',
                        'disposition' => ['default' => 1, 'comment' => 1], 'tags' => ['title' => 'Commentary']],
                ],
            ]),
        ]);

        $phone = FFMpeg::open('uploads/phone.mp4');

        $phone->export()->resize(width: 540)->save('videos/upright.mp4');
        $phone->export()->video('copy')->audio('copy')->save('videos/copy.mkv');
        $phone->export()->withoutMetadata()->metadata('artist', 'Pascal')->save('videos/clean.mp4');

        $upright = FFMpeg::open('videos/upright.mp4')->probe();
        $copy = FFMpeg::open('videos/copy.mkv')->probe();
        $clean = FFMpeg::open('videos/clean.mp4')->probe();

        $this->assertSame([540, 960], [$upright->video()->width(), $upright->video()->height()]);
        $this->assertNull($upright->video()->get('side_data_list'));
        $this->assertSame([1920, 1080], [$copy->video()->width(), $copy->video()->height()]);
        $this->assertSame(90, $copy->video()->get('side_data_list.0.rotation'));
        $this->assertSame('Holiday', $upright->tag('title'));
        $this->assertSame('Holiday', $copy->tag('title'));
        $this->assertNull($clean->tag('title'));
        $this->assertSame('Pascal', $clean->tag('artist'));
        $this->assertSame(1, $copy->audio()->get('disposition.comment'));
        $this->assertSame('Commentary', $copy->audio()->get('tags.title'));
        $this->assertNull($clean->audio()->get('tags.title'));
    }

    public function test_exports_ffmpeg_refuses_fail_while_valid_ones_save(): void
    {
        FFMpeg::fake([
            'uploads/intro.mp4' => FFMpeg::video(duration: 5, width: 320, height: 180),
            'uploads/odd.mp4' => FFMpeg::video(width: 319, height: 180),
        ]);

        Storage::put('uploads/odd.mp4', 'video');

        $intro = FFMpeg::open('uploads/intro.mp4');
        $failures = [
            fn () => $intro->export()->crop(640, 360)->save('videos/crop.mp4'),
            fn () => $intro->export()->video('copy')->audio('copy')->save('videos/copy.webm'),
            fn () => $intro->export()->audio('aac')->save('videos/audio.mp3'),
        ];

        foreach ($failures as $failure) {
            $this->assertThrows($failure, fn (MediaException $exception) => $exception->category === 'exit');
        }

        $intro->export()->crop(160, 90)->save('videos/crop.mp4');
        $intro->export()->video('libvpx-vp9')->save('videos/intro.webm');
        FFMpeg::open('uploads/odd.mp4')->export()->video('libx264')->videoOptions(['-pix_fmt', 'yuv444p'])
            ->save('videos/odd.mp4');

        $this->assertSame(160, FFMpeg::open('videos/crop.mp4')->probe()->video()->width());
        FFMpeg::assertSavedTimes('videos/*', 3);
    }

    public function test_shortest_ends_every_stream_with_the_shortest_one(): void
    {
        Storage::put('music/voice.m4a', 'audio');

        FFMpeg::fake([
            'uploads/intro.mp4' => FFMpeg::video(duration: 5, audio: false),
            'music/voice.m4a' => FFMpeg::audio(duration: 3),
        ]);

        $export = FFMpeg::open('uploads/intro.mp4')->export();

        $export->addInput(FFMpeg::open('music/voice.m4a'));
        $export->mapVideo()->mapAudio(input: 1)->withoutMetadata(chapters: true)
            ->outputOptions(['-shortest'])->save('videos/voiced.mp4');

        $probe = FFMpeg::open('videos/voiced.mp4')->probe();

        $this->assertSame(3.0, $probe->duration());
        $this->assertSame('3.000000', $probe->video()->get('duration'));
    }

    public function test_probe_queries_answer_with_the_selected_entries_and_decoded_keyframes(): void
    {
        FFMpeg::fake(['uploads/intro.mp4' => FFMpeg::video(duration: 4.2, frameRate: 30)]);

        $keyframes = FFMpeg::open('uploads/intro.mp4')->probeQuery()->selectStreams('v:0')
            ->keyframes()->countFrames()->countPackets()->get()->toArray();

        $stream = FFMpeg::open('uploads/intro.mp4')->probeQuery()->selectStreams('v:0')->readPackets(3)
            ->entries(['stream' => ['index'], 'format' => ['duration']])->get()->toArray();

        $this->assertCount(3, $keyframes['frames']);
        $this->assertSame(['3', '126'], [
            $keyframes['streams'][0]['nb_read_frames'], $keyframes['streams'][0]['nb_read_packets'],
        ]);
        $this->assertSame(['index', 'disposition', 'tags'], array_keys($stream['streams'][0]));
        $this->assertSame('4.200000', $stream['format']['duration']);
    }

    public function test_capabilities_list_what_the_test_adds(): void
    {
        FFMpeg::fake();

        $this->assertFalse(FFMpeg::capabilities()->has('encoders', 'h264_nvenc'));
        $this->assertSame([], FFMpeg::capabilities()->available('hardware_accelerators'));

        FFMpeg::fake()->withCapabilities(['encoders' => ['h264_nvenc'], 'hardware_accelerators' => ['cuda']]);
        FFMpeg::fake()->withCapabilities(['encoders' => ['libfdk_aac'], 'filters' => ['zscale', 'tonemap']]);

        $capabilities = FFMpeg::capabilities();

        $this->assertTrue($capabilities->has('encoders', 'h264_nvenc'));
        $this->assertTrue($capabilities->has('encoders', 'libfdk_aac'));
        $this->assertTrue($capabilities->has('encoders', 'libx264'));
        $this->assertSame(['cuda'], $capabilities->available('hardware_accelerators'));
        $this->assertSame([], $capabilities->missing(['filters' => ['zscale', 'tonemap', 'scale']]));
        $this->assertThrows(
            fn () => FFMpeg::fake()->withCapabilities(['decoders' => ['h264_cuvid']]),
            InvalidArgumentException::class,
            'The capability category [decoders] must be one of',
        );
    }

    public function test_exports_fail_only_the_given_number_of_times(): void
    {
        FFMpeg::fake()->failSaving('videos/*.mp4', category: 'signal', times: 2);

        $export = fn () => FFMpeg::open('uploads/intro.mp4')->export()->save('videos/intro.mp4');

        $this->assertThrows($export, fn (MediaException $exception) => $exception->category === 'signal');
        $this->assertThrows($export, fn (MediaException $exception) => $exception->category === 'signal');

        $export();

        FFMpeg::assertSavedTimes('videos/intro.mp4', 1);
        $this->assertThrows(
            fn () => FFMpeg::fake()->failSaving('videos/*.mp4', times: 0),
            InvalidArgumentException::class,
        );
    }

    public function test_live_sessions_are_recorded_and_unreachable_cameras_exhaust_their_retries(): void
    {
        FFMpeg::fake([
            'rtsp://garage.local/*' => FFMpeg::video(duration: 30),
            'rtsp://porch.local/*' => FFMpeg::failure(),
        ]);

        $result = FFMpeg::liveHls('rtsp://garage.local/stream', segmentDuration: 2, window: 6)->run('live/garage');

        $this->assertSame(['completed', 15], [$result->status, $result->publishedSegments]);
        FFMpeg::assertSaved(fn (RecordedExport $export) => $export->is(PendingLiveHls::class)
            && $export->path === 'live/garage/index.m3u8'
            && $export->inputs === [['disk' => null, 'path' => 'rtsp://garage.local/stream']]
            && $export->result === $result
            && count($export->paths) === 7);

        $started = hrtime(true);

        $this->assertThrows(
            fn () => FFMpeg::liveHls('rtsp://porch.local/stream')->retry(maxRetries: 2, delay: 5)->run('live/porch'),
            fn (MediaException $exception) => $exception->category === 'source',
        );
        $this->assertLessThan(1, (hrtime(true) - $started) / 1e9);
        FFMpeg::assertNotSaved('live/porch/*');
    }

    public function test_inputs_must_be_described_with_the_factories(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The fake input [uploads/*.mp4] must be described with');

        FFMpeg::fake(['uploads/*.mp4' => ['duration' => 10]]);
    }
}

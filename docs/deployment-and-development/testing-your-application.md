# Testing Your Application

The `fake` method replaces FFmpeg and FFprobe with a fake, so your feature tests need no binaries and don't wait for encodes. Validation, storage, events, and queued jobs keep running as they do in production, while the fake answers every probe and writes a placeholder file for every output.

> [!NOTE]
> Laravel PHP and Laravel Rust provide the `fake` method. Laravel Go has no FFmpeg fake yet, so its feature tests run the configured FFmpeg and FFprobe binaries. To check that a Go handler queues an export, fake the queue with `queuetest.New` and assert `AssertPushed[ffmpeg.ExportJob]`.

## Faking FFmpeg

To fake FFmpeg, call the `fake` method before the code under test runs, then assert what your application exported:

::: code-group

```php [Laravel PHP]
use Illuminate\Http\UploadedFile;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake();

$this->post('/videos', [
    'video' => UploadedFile::fake()->create('intro.mp4', 2048, 'video/mp4'),
]);

FFMpeg::assertSaved('posters/*.jpg');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let ffmpeg = Ffmpeg::fake().await;

// Post the upload to the route under test...

ffmpeg.assert_saved("posters/*.jpg");
```

:::

The Rust fake belongs to the current application, so call `Ffmpeg::fake` inside it, such as in a `#[laravel::test]` test that takes the `Application`. Keep the returned handle until your assertions have run. Dropping it lets the configured binaries run again.

Every input probes as a ten-second 1920x1080 H.264 video at 30 frames per second with stereo AAC audio. Inputs with a PNG, JPEG, audio, or subtitle extension probe as that kind of file, and real PNG and JPEG images keep their size. Inputs must still exist on their disk, so a wrong disk or path fails the way it does in production.

### Describing Inputs

To give an input other metadata, you may describe it with a path pattern and fake media. A pattern matches the path on the input's disk or a URL the application opens directly, and may contain `*` wildcards:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake([
    'uploads/long.mp4' => FFMpeg::video(duration: 754.2),
    'uploads/vertical-*.mov' => FFMpeg::video(width: 1080, height: 1920, codec: 'hevc'),
    'uploads/silent.mp4' => FFMpeg::video(audio: false),
    'podcasts/*.mp3' => FFMpeg::audio(duration: 3600, channels: 1),
    'logos/*.png' => FFMpeg::image(width: 400, height: 120),
    'https://cdn.example.com/*' => FFMpeg::video(frameRate: 25),
]);
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;
use laravel_ffmpeg::testing::FakeMedia;

let ffmpeg = Ffmpeg::fake()
    .await
    .with("uploads/long.mp4", FakeMedia::video().duration(754.2))
    .with("uploads/vertical-*.mov", FakeMedia::video().size(1080, 1920).codec("hevc"))
    .with("uploads/silent.mp4", FakeMedia::video().without_audio())
    .with("podcasts/*.mp3", FakeMedia::audio().duration(3600.0).channels(1))
    .with("logos/*.png", FakeMedia::image().size(400, 120))
    .with("https://cdn.example.com/*", FakeMedia::video().frame_rate(25.0));
```

:::

The first matching pattern wins. For anything the other factories don't describe, the `metadata` factory accepts FFprobe's JSON output:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake([
    'uploads/master.mov' => FFMpeg::metadata([
        'format' => ['duration' => '12.000000'],
        'streams' => [
            ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'prores', 'width' => 3840, 'height' => 2160],
        ],
    ]),
]);
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;
use laravel_ffmpeg::testing::FakeMedia;
use serde_json::json;

let ffmpeg = Ffmpeg::fake().await.with(
    "uploads/master.mov",
    FakeMedia::metadata(json!({
        "format": {"duration": "12.000000"},
        "streams": [
            {"index": 0, "codec_type": "video", "codec_name": "prores", "width": 3840, "height": 2160},
        ],
    })),
);
```

:::

A file may also carry its own description. Every copy of it probes the same, whatever name it gets, so no pattern is needed. PHP's `upload` method returns a fake upload to post, and the Rust `bytes` method returns the contents to store on the disk the test reads:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$this->post('/podcasts', [
    'episode' => FFMpeg::audio(duration: 3600, channels: 1)->upload('episode.mp3'),
]);
```

```rust [Laravel Rust]
use laravel::storage;
use laravel_ffmpeg::testing::FakeMedia;

let episode = FakeMedia::audio().duration(3600.0).channels(1);

storage::disk("uploads")?
    .put("episodes/42.mp3", episode.bytes())
    .await?;
```

:::

Fake media of a still image is a real PNG or JPEG at its size.

### Preventing Stray Media

To make sure every input your tests open is described, you may prevent stray media. An input that matches no pattern then fails with an error that names its path and disk, instead of probing as the default video:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake()->preventStrayMedia();
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let ffmpeg = Ffmpeg::fake().await.prevent_stray_media();
```

:::

Files that carry their own description, the files your exports wrote, and real PNG and JPEG images still describe themselves.

### Fake Outputs

Exports publish their files to the same disks and paths as a real export, so the receipt's `files` and Laravel's storage assertions work as usual. Media files are placeholders that carry the metadata of the encoded streams, so opening an export again probes its clipped duration, new size, and codecs. Frames are real PNG or JPEG images at the output size. HLS playlists and DASH manifests list one segment per segment duration, laid out the way FFmpeg lays them out.

Waveform peaks read silence of the input's length, so their frame and bucket counts follow its duration and sample rate. The `loudnorm` filter reports an input at -20 LUFS and reaches the requested targets, and the `volumedetect` filter reports a mean volume of -20 dB and a maximum of -3 dB.

Progress observers and export events receive 0, 50, and 100 percent of each encoding.

### Faking Capabilities

The fake FFmpeg build lists common software encoders, muxers, filters, and protocols, but no hardware encoders or acceleration methods. To test code that reads the capabilities report, you may list more names:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake()->withCapabilities([
    'encoders' => ['h264_nvenc'],
    'hardware_accelerators' => ['cuda'],
]);
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let ffmpeg = Ffmpeg::fake()
    .await
    .with_capabilities("encoders", &["h264_nvenc"])
    .with_capabilities("hardware_accelerators", &["cuda"]);
```

:::

The categories are `encoders`, `muxers`, `filters`, `bitstream_filters`, `hardware_accelerators`, `input_protocols`, and `output_protocols`. The fake encodes with any encoder, listed or not.

## Simulating Failures

To make an input fail, describe it with the `failure` factory. By default, probing fails the way it does for a corrupt upload, so `is_valid` returns `false` and exports fail:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake([
    'uploads/broken.mp4' => FFMpeg::failure(),
    'uploads/huge.mov' => FFMpeg::failure(phase: 'encoding', category: 'signal', diagnostics: 'Killed'),
]);
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;
use laravel_ffmpeg::testing::{FailureKind, FailurePhase, FakeMedia};

let ffmpeg = Ffmpeg::fake()
    .await
    .with("uploads/broken.mp4", FakeMedia::failure())
    .with(
        "uploads/huge.mov",
        FakeMedia::video().failing(FailurePhase::Encoding, FailureKind::Signal),
    );
```

:::

An encoding failure probes successfully and fails while encoding, which dispatches a failed export event and fails a queued job, so you may test retries and failure handling. In Rust, `FailureKind::Exit` returns `Error::Process`, `Timeout` returns `Error::Timeout`, and `Signal` returns `Error::Interrupted`.

To fail an export instead of an input, you may pass a pattern that matches the path the export saves to. Its inputs still probe successfully, so other exports of the same upload, such as its poster, still save:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake()->failSaving('videos/*/master.m3u8', category: 'timeout');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;
use laravel_ffmpeg::testing::FailureKind;

let ffmpeg = Ffmpeg::fake()
    .await
    .fail_saving("videos/*/master.m3u8", FailureKind::Timeout);
```

:::

To fail only the first attempts, such as to test a job that is retried, pass the number of attempts as well:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake()->failSaving('videos/*/download.mp4', category: 'signal', times: 1);
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;
use laravel_ffmpeg::testing::FailureKind;

let ffmpeg = Ffmpeg::fake()
    .await
    .fail_saving_times("videos/*/download.mp4", FailureKind::Signal, 1);
```

:::

## Asserting Exports

The fake records every export your application saves to a disk. A path pattern matches the destination and every published file of an export, such as an HLS segment:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Testing\RecordedExport;

FFMpeg::assertSaved('videos/720p.mp4');
FFMpeg::assertSaved(fn (RecordedExport $export) => $export->disk === 'videos');
FFMpeg::assertSavedTimes('thumbnails/*.jpg', 3);
FFMpeg::assertNotSaved('videos/1080p.mp4');
FFMpeg::assertNothingSaved();
```

```rust [Laravel Rust]
# let ffmpeg = laravel_ffmpeg::Ffmpeg::fake().await;
ffmpeg.assert_saved("videos/720p.mp4");
ffmpeg.assert_saved_where(|export| export.output.disk == "videos");
ffmpeg.assert_saved_times("thumbnails/*.jpg", 3);
ffmpeg.assert_not_saved("videos/1080p.mp4");
ffmpeg.assert_nothing_saved();
```

:::

The `saved` method returns the recorded exports, so you may inspect one in detail:

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$export = FFMpeg::saved('videos/1/master.m3u8')->sole();

$this->assertSame('videos', $export->disk);
```

```rust [Laravel Rust]
# let ffmpeg = laravel_ffmpeg::Ffmpeg::fake().await;
let export = &ffmpeg.saved()[0];

assert_eq!(export.output.path, "videos/1/master.m3u8");
assert!(export.result.files.iter().any(|file| file.path.ends_with(".ts")));
```

:::

A Rust `SavedExport` has the `plan` of the export, its disk `inputs`, the `output` the application saved to, and the `result` it received. The `plan` is `None` for renders that take no plan, such as compositions, `MediaService::execute`, and `MediaService::storyboard`. A parallel HLS export is recorded once, as the versioned master playlist its finalizer publishes. Its parts aren't recorded, and its record lists no `inputs`. PHP records also carry the compiled command, and their `variant` and `matches` methods compare an export with an encoding profile. See [Asserting Exports](https://github.com/protonemedia/laravel-ffmpeg#asserting-exports) in the PHP package's README.

> [!NOTE]
> The fake proves your application's flow, not the media. Test codec and filter behavior against a real FFmpeg build of release 9.0 or later.

## Testing Queued Exports {#testing-queued-exports}

A queued export runs through the fake as well, so on Laravel's `sync` test queue, `assert_saved` passes once the job has run. To assert that your application queued an export without running it, fake Laravel's queue before the code under test runs:

::: code-group

```php [Laravel PHP]
use Illuminate\Support\Facades\Queue;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

Queue::fake();

FFMpeg::fake();

$this->post('/lessons/42/conversions');

FFMpeg::assertQueued('lessons/encoded.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::ExportJob;

let queue = laravel::queue::fake();

// Run the code that queues the export...

queue.assert_pushed_where::<ExportJob>(|job| {
    job.plan().output().path == "lessons/encoded.mp4"
});
```

:::

PHP records the export before dispatching it, so `assertQueued`, `assertQueuedTimes`, `assertNotQueued`, and `assertNothingQueued` accept a path pattern, an array of properties, or a closure. Its queued records also carry the `connection`, `queue`, and `parallel` properties.

A Rust `ExportJob` returns its `ExportPlan` from the `plan` method, whose `input` and `output` methods return the source and destination. `CompositionJob::plan` returns a `CompositionPlan` with its `inputs` and `outputs`. `ParallelHlsJob::export` returns the ticket, whose `master` method names the versioned master playlist. The queue fake decrypts each job as a worker would, so the test application needs its encryption key.

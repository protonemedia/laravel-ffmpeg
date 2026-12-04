# Testing

## Faking FFmpeg

Call `FFMpeg::fake()->preventStrayMedia()` in the `setUp` method of the application's base `TestCase`. The fake answers every FFprobe and FFmpeg call without the binaries, while builders, validation, storage, events, and queued jobs run for real. Exports publish placeholder files to their disks, and the fake records each export for the assertions. `preventStrayMedia()` makes an input that nothing describes throw an exception naming its path and disk, instead of probing as a default video:

```php
namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FFMpeg::fake()->preventStrayMedia();
    }
}
```

Post uploads made with the `upload()` method of fake media, so the test describes each file where it creates it:

```php
namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Testing\RecordedExport;
use Tests\TestCase;

class EncodeVideoTest extends TestCase
{
    public function test_uploaded_videos_are_encoded_at_720p(): void
    {
        Storage::fake('uploads');
        Storage::fake('videos');

        $this->post('/videos', [
            'video' => FFMpeg::video(duration: 754.2, width: 1920, height: 1080)->upload('intro.mov'),
        ]);

        FFMpeg::assertSaved(fn (RecordedExport $export) => $export->disk === 'videos'
            && $export->path === 'videos/1/720p.mp4'
            && $export->hasOption('-crf:v', 23));

        Storage::disk('videos')->assertExists('videos/1/720p.mp4');
    }
}
```

- Describe media with `FFMpeg::video()`, `FFMpeg::audio()`, `FFMpeg::image()`, `FFMpeg::metadata($ffprobeJson)`, or `FFMpeg::failure()`. The file from `upload()` carries that description, so every copy the application stores probes the same, whatever random name `store()` gives it. It reports a matching MIME type, such as `video/mp4` for `intro.mp4`, and is only a few hundred bytes, so add `->size($kilobytes)` for a `min` validation rule.
- For inputs the test doesn't upload, such as files seeded on a disk or remote URLs, pass `FFMpeg::fake()` an array of patterns and fake media. Pattern keys use `*` wildcards and match the path on the input's disk, the URL given to `openUrl()` or `openRtsp()`, or the original name of an `UploadedFile`. A pattern on an upload's original name stops matching once the application stores it under another name, so post `upload()` files instead.
- Without `preventStrayMedia()`, an input that nothing describes probes as a ten-second 1920x1080 H.264 video with stereo AAC audio. A `.png` or `.jpg` input probes as an image, and an audio or subtitle extension as that kind of file. Files the fake exported and real PNG and JPEG images always describe themselves.
- Inputs must exist on their disk. Store the file first, as an upload does.
- `still()` and watermark image edits read the image bytes, so give them `UploadedFile::fake()->image('logo.png', 400, 120)`.
- Exports FFmpeg refuses fail like they do with real FFmpeg: odd dimensions for `libx264` with a 4:2:0 pixel format, a crop larger than its input or a pad smaller than it, and codecs WebM or MP3 don't accept, such as `video('copy')` of H.264 into a `.webm` file.
- Outputs inherit the input's container tags, stream tags, and dispositions unless `withoutMetadata()` drops them. A video with a display rotation, such as a portrait phone video, is turned upright before its filters, and a copied stream keeps its rotation.
- An `FFMpeg::image()->upload()` is a real PNG or JPEG at its size, so it passes the `image` and `dimensions` validation rules.
- The fake can't know where copied video has its keyframes, so a copied HLS stream gets one segment per segment duration. Check segment counts of copied streams against a real build.
- The fake build lists no hardware encoders or acceleration methods. For code that branches on `FFMpeg::capabilities()`, list them with `FFMpeg::fake()->withCapabilities(['encoders' => ['h264_nvenc'], 'hardware_accelerators' => ['cuda']])`. The other categories are `muxers`, `filters`, `bitstream_filters`, `input_protocols`, and `output_protocols`.
- A `liveHls()` session runs through the fake: it publishes one segment per segment duration of the source, completes, and is recorded as saved with its playlist path and `LiveHlsResult`. A source described with `FFMpeg::failure()` exhausts its retries at once and throws a `MediaException` with the `source` category.

## Asserting Exports

`assertSaved`, `assertSavedTimes`, `assertNotSaved`, and `assertNothingSaved` take a path pattern, an array of `RecordedExport` properties, or a closure that receives the `RecordedExport`. The `queued` family is the same: `assertQueued`, `assertQueuedTimes`, `assertNotQueued`, and `assertNothingQueued`. `FFMpeg::saved()` and `FFMpeg::queued()` return the records as a collection:

```php
use ProtoneMedia\LaravelFFMpeg\PendingHlsExport;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$export = FFMpeg::saved('videos/1/master.m3u8')->sole();

$export->is(PendingHlsExport::class);
$export->disk;
$export->path;
$export->paths; // Every destination and published file, such as HLS segments.
$export->inputs; // [['disk' => 'uploads', 'path' => 'videos/intro.mov']]
$export->command; // The redacted arguments, as inspect() returns them.
$export->variants; // ['360p', '720p']
$export->variant('720p')->hasOption('-b:v', '2500k');
$export->matches($profile); // $profile is a builder configured like the expected export.
```

Assert an option of one HLS variant or DASH representation with `variant($name)->hasOption()`, because `hasOption()` on the export searches every output of the command.

## Testing Queued Exports

The fake records a queued export when it is dispatched, and the job still runs. On the `sync` test queue the job runs at once, so both `assertQueued` and `assertSaved` pass. To check only the dispatch, add `Queue::fake()`:

```php
namespace Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Tests\TestCase;

class QueueVideoTest extends TestCase
{
    public function test_videos_are_streamed_from_the_media_queue(): void
    {
        Queue::fake();
        Storage::fake('uploads');

        Storage::disk('uploads')->put('videos/intro.mov', 'source');

        FFMpeg::fake();

        $this->post('/videos/1/stream');

        FFMpeg::assertQueued(['path' => 'videos/1/master.m3u8', 'queue' => 'media']);
        FFMpeg::assertNothingSaved();
    }
}
```

A job built with `queued()->job()` for `Bus::chain()` is recorded as queued once it's built, and as saved once it runs. A parallel HLS export needs the `job_batches` table. The recorded `connection` and `queue` are the job's after any `configureJob()` callback.

## Simulating Failures

`FFMpeg::failure()` makes probing fail like a corrupt upload: `isValid()` returns `false` and exports throw a `MediaException`. Pass `phase: 'encoding'` to probe successfully and fail while encoding, which dispatches `ExportFailed` and fails a queued job:

```php
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::fake([
    'uploads/broken.mp4' => FFMpeg::failure(),
    'uploads/huge.mov' => FFMpeg::failure(phase: 'encoding', category: 'signal', diagnostics: 'Killed'),
]);
```

The `phase` is `probing`, `analysis`, or `encoding`, and the `category` is `input`, `dimensions`, `encoder`, `exit`, `timeout`, or `signal`.

To fail one export while its inputs probe successfully, call `failSaving()` with a pattern for the path given to `save()`. Other exports of the same input, such as a poster, still save, and a parallel HLS export fails by its master playlist path:

```php
FFMpeg::fake()->failSaving('videos/*/hls/*', category: 'signal', diagnostics: 'Killed');
```

Pass `times: 1` to fail only the first attempt, such as to test a job that calls `$this->release()` on a transient failure. Call the job's `handle` method twice with `withFakeQueueInteractions()`, then assert `assertReleased` on the first instance and `assertSaved` after the second.

`failSaving()` fails an encoding, so it doesn't affect `mergeHls()`, which encodes nothing, or a `liveHls()` session. Describe a live session's camera with `FFMpeg::failure()` instead.

## Inspecting Commands

The `inspect` method returns the FFmpeg arguments without reading inputs or running a process, so a unit test may assert an encoding profile without the fake. Inputs and outputs appear as placeholders such as `[input:0]`:

```php
namespace Tests\Unit;

use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Tests\TestCase;

class WebVideoProfileTest extends TestCase
{
    public function test_web_videos_use_h264_at_1280_pixels_wide(): void
    {
        $arguments = FFMpeg::disk('uploads')
            ->open('videos/intro.mov')
            ->export()
            ->video('libx264', crf: 23)
            ->audio('aac', bitrate: '128k')
            ->resize(width: 1280)
            ->inspect();

        $this->assertContains('libx264', $arguments);
        $this->assertContains('scale=w=1280:h=-2:reset_sar=1', $arguments);
    }
}
```

The fake proves the application's flow, not the media. Test codec and filter behavior against a real FFmpeg build of release 9.0 or later.

## Checking the FFmpeg Build

The `ffmpeg:doctor` Artisan command checks that FFmpeg and FFprobe report the same release, 9.0 or later, and that the temporary directory is writable. It exits with a nonzero code when a required encoder, muxer, filter, or protocol is missing, so you may run it in a deployment script:

```shell
php artisan ffmpeg:doctor --encoder=libx264 --encoder=aac --muxer=hls
```

Within the application, `FFMpeg::capabilities()->require(['encoders' => ['libx264', 'aac']])` performs the same check.

# Testing

## Faking FFmpeg

Call `FFMpeg::fake()` in every feature test that runs code using the package. The fake answers every FFprobe and FFmpeg call without the binaries, while builders, validation, storage, events, and queued jobs run for real. Exports publish placeholder files to their disks, and the fake records each export for the assertions:

```php
namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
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

        FFMpeg::fake([
            '*.mov' => FFMpeg::video(duration: 754.2, width: 1920, height: 1080),
        ]);

        $this->post('/videos', [
            'video' => UploadedFile::fake()->create('intro.mov', 2048, 'video/quicktime'),
        ]);

        FFMpeg::assertSaved(fn (RecordedExport $export) => $export->disk === 'videos'
            && $export->path === 'videos/1/720p.mp4'
            && $export->hasOption('-crf:v', 23));

        Storage::disk('videos')->assertExists('videos/1/720p.mp4');
    }
}
```

- An input that no pattern describes probes as a ten-second 1920x1080 H.264 video with stereo AAC audio. A `.png` or `.jpg` input probes as an image, and an audio or subtitle extension as that kind of file.
- Pattern keys use `*` wildcards and match the path on the input's disk, the URL given to `openUrl()` or `openRtsp()`, or the original name of an `UploadedFile`. Describe inputs with `FFMpeg::video()`, `FFMpeg::audio()`, `FFMpeg::image()`, `FFMpeg::metadata($ffprobeJson)`, or `FFMpeg::failure()`.
- Inputs must exist on their disk. Store the file first, as an upload does.
- `still()` and watermark image edits read the image bytes, so give them `UploadedFile::fake()->image('logo.png', 400, 120)`.
- Odd dimensions for `libx264` fail like they do with real FFmpeg.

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

A job built with `queued()->job()` for `Bus::chain()` is recorded as saved once it runs, not as queued. A parallel HLS export needs the `job_batches` table.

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

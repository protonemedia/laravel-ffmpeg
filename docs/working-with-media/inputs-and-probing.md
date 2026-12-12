# Opening and Probing Media

## Opening Files

To open a file on the application's default disk, provide its key relative to the disk root.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$media = FFMpeg::open('lesson.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let media = Ffmpeg::open_default("lesson.mp4").await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Open(ctx context.Context) (*ffmpeg.StagedMedia, error) {
	return ffmpeg.From(ctx).OpenDefault(ctx, "lesson.mp4")
}
```

:::

You may choose a named disk for files stored elsewhere.

::: code-group

```php [Laravel PHP]
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$media = FFMpeg::disk(Storage::disk('s3'))
    ->open('lesson.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let media = Ffmpeg::open_disk("s3", "lesson.mp4").await?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
media, err := ffmpeg.From(ctx).OpenDisk(ctx, "s3", "lesson.mp4")
# 	_ = media
# 	return err
# }
```

:::

PHP remembers the selected disk and reads the file at processing time. It reads local files in place and streams remote files into private storage. Scoped and read-only input disks retain their boundaries. PHP checks the nearest existing local destination directory before encoding and reports `permission` if it isn't writable. A remote write to a read-only destination fails during publication.

Rust's `Ffmpeg::open_default` and `Ffmpeg::open_disk` stage a standalone disk file as soon as you await the call. You may call media methods such as `probe` on the returned `StagedMedia`, or use `path` to access its temporary file. To defer the read for an encode, build a plan with `from_disk` or `from_default`. A destination write may fail after encoding.

Go's `OpenDefault` and `OpenDisk` methods stage the file the same way and return a `*ffmpeg.StagedMedia`. It embeds the `*ffmpeg.Media`, and its `Path` method returns the temporary file. Call `Close` to remove the copy once you no longer need it. To defer the read for an encode, start with `FromDisk` or `FromDefault`.

### Uploads and Local Files

In a request handler, you may open an `UploadedFile` directly. PHP retrieves the file from the current `Request`. The Rust handler receives `ffmpeg: Inject<MediaService>` and borrows `upload` from its validated form. The Go handler passes the `*web.Upload` of its validated form, and the media keeps a private copy after the request ends.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $request is the current HTTP request.
$media = FFMpeg::open($request->file('video'));
```

```rust [Laravel Rust]
let media = ffmpeg.engine().open_upload(upload)?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/web"
# )
#
# func _(r *web.Request, upload *web.Upload) error {
media, err := ffmpeg.From(r).Engine().OpenUpload(upload)
# 	_ = media
# 	return err
# }
```

:::

For a trusted file outside a Laravel disk, pass a local file object in PHP or open its filesystem path in Rust and Go. This reads the file in place. Disk keys accept relative paths.

::: code-group

```php [Laravel PHP]
use Illuminate\Http\File;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$media = FFMpeg::open(new File('/absolute/path/lesson.mp4'));
```

```rust [Laravel Rust]
let media = ffmpeg.engine().open("/absolute/path/lesson.mp4");
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
media := ffmpeg.From(ctx).Engine().Open("/absolute/path/lesson.mp4")
# 	_ = media
# 	return nil
# }
```

:::

### HTTP Sources

To stream a public HTTP or HTTPS source, supply its URL explicitly.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$public = FFMpeg::openUrl('https://cdn.example.com/lesson.mp4');
```

```rust [Laravel Rust]
let public = ffmpeg.engine().open_url("https://cdn.example.com/lesson.mp4")?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
public, err := ffmpeg.From(ctx).Engine().OpenURL("https://cdn.example.com/lesson.mp4")
# 	_ = public
# 	return err
# }
```

:::

For a source that requires headers, download it into a private file before handing it to FFmpeg. Rust's `download_url` and Go's `DownloadURL` perform the download immediately.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$private = FFMpeg::openUrl(
    'https://media.example.com/private/lesson.mp4',
    headers: ['Authorization' => 'Bearer '.config('services.media.token')],
    download: true,
);
```

```rust [Laravel Rust]
use laravel_ffmpeg::HeaderMap;

let token = std::env::var("MEDIA_TOKEN")?;
let mut headers = HeaderMap::new();
headers.insert("Authorization", format!("Bearer {token}").parse()?);

let engine = ffmpeg.engine().clone();
let private = laravel::task::spawn_blocking(move || {
    engine.download_url("https://media.example.com/private/lesson.mp4", headers)
}).await??;
```

```go [Laravel Go]
# import (
# 	"context"
# 	"net/http"
# 	"os"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
headers := http.Header{}
headers.Set("Authorization", "Bearer "+os.Getenv("MEDIA_TOKEN"))

private, err := ffmpeg.From(ctx).Engine().
	DownloadURL("https://media.example.com/private/lesson.mp4", headers)
# 	_ = private
# 	return err
# }
```

:::

> [!WARNING]
> Direct input URLs appear in FFmpeg's process arguments. Keep reusable credentials out of them. Authenticated downloads enforce deadlines, reject redirects and verify TLS for HTTPS. PHP requires `download: true` for headers and publishes URL inputs to `filesystems.default` unless you choose another disk.

## Inspecting Media {#inspecting-media}

A full probe returns the duration in seconds, available streams, chapters and raw container metadata. The duration and first video stream may be absent.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$metadata = $media->probe();

$metadata->duration(); // Nullable seconds.
$video = $metadata->video();
$width = $video?->width();
$metadata->audioStreams();
$metadata->chapters();
$metadata->get('format.tags.title');
$metadata->toArray();
```

```rust [Laravel Rust]
let metadata = media.probe()?;
let duration = metadata.duration();                        // Option<f64>, in seconds
let width = metadata.video().and_then(|stream| stream.width());
let audio_tracks = metadata.audio_streams();
let chapters = metadata.chapters();
let title = metadata.get("format.tags.title");
let json = metadata.as_json();
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
metadata, err := media.Probe()
if err != nil {
	return err
}

duration, known := metadata.Duration() // Seconds, and whether FFprobe reported them
video, hasVideo := metadata.Video()
width, _ := video.Width()
audioTracks := metadata.AudioStreams()
chapters := metadata.Chapters()
title, _ := metadata.Get("format.tags.title")
json := metadata.JSON()
# 	_, _, _, _, _, _, _, _ = duration, known, hasVideo, width, audioTracks, chapters, title, json
# 	return nil
# }
```

:::

Rust returns a `ProbeResult`. Its `as_json` method borrows the FFprobe data. Run a synchronous probe on a blocking worker inside an async request handler. Go also returns a `*ffmpeg.ProbeResult`. Its optional values come with a second `bool` result, and its `JSON` method returns the FFprobe data.

### Validating an Upload

The validity check returns `false` when FFprobe cannot read the upload or finds neither motion video nor audio. You may use it to reject the file before processing.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $request is the current HTTP request.
$upload = FFMpeg::open($request->file('video'));
abort_unless($upload->isValid(), 422);
```

```rust [Laravel Rust]
use laravel::{container::Inject, http::UploadedFile, validation::Valid};
use laravel_ffmpeg::laravel::MediaService;

#[laravel::input]
#[validate(authenticated)]
struct UploadLesson {
    video: UploadedFile,
}

async fn validate_video(
    ffmpeg: Inject<MediaService>,
    Valid(form): Valid<UploadLesson>,
) -> laravel::Result<()> {
    let media = ffmpeg.engine().open_upload(&form.video)?;
    let valid = laravel::task::spawn_blocking(move || media.is_valid()).await?;
    laravel::abort_unless(valid, 422)
}
```

```go [Laravel Go]
# package lessons
#
# import (
# 	"net/http"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/validation"
# 	"go.laravel.com/validation/rule"
# 	"go.laravel.com/web"
# )
#
type UploadLesson struct {
	Video *web.Upload `json:"video"`
}

func (f *UploadLesson) Rules() validation.Rules {
	return validation.For(f, rule.Field(&f.Video, rule.Required))
}

func ValidateVideo(r *web.Request) *web.Response {
	form, err := r.Validate[UploadLesson]()
	if err != nil {
		return web.Fail(err)
	}

	media, err := ffmpeg.From(r).Engine().OpenUpload(form.Video)
	if err != nil {
		return web.Fail(err)
	}

	if !media.IsValid() {
		return web.Abort(http.StatusUnprocessableEntity)
	}

	return web.NoContent()
}
```

:::

A successful probe reads enough of the container to identify its streams. A truncated faststart MP4 may still pass because the header precedes the damaged frames. The subsequent encode may fail while decoding. PHP classifies that failure as `input`.

### Caching Metadata {#caching-metadata}

For repeated reads of the same version, supply a cache, a versioned key and an expiry. This example keeps the metadata for ten minutes.

::: code-group

```php [Laravel PHP]
use Illuminate\Support\Facades\Cache;

// $media is the opened source.
$metadata = $media->probeCached(
    Cache::store('redis'),
    versionedKey: 'tenant:42:lesson:7:object-version:abc123',
    ttl: 600,
);
```

```rust [Laravel Rust]
use std::time::Duration;
use laravel_ffmpeg::probe::ProbeCache;

let mut cache = ProbeCache::default();
let metadata = media.probe_cached(
    &mut cache,
    "tenant:42:lesson:7:object-version:abc123",
    Duration::from_secs(600),
)?;
```

```go [Laravel Go]
# import (
# 	"time"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
var cache ffmpeg.ProbeCache

metadata, err := media.ProbeCached(&cache, "tenant:42:lesson:7:object-version:abc123", 10*time.Minute)
# 	_ = metadata
# 	return err
# }
```

:::

PHP accepts a Laravel cache repository, including Redis. Rust's `ProbeCache` and Go's `ffmpeg.ProbeCache` keep snapshots in memory. Reuse the same instance across calls, or integrate a shared cache in your application. A disk object opened with the `MediaService` of Rust or Go has already been staged before the cache lookup.

> [!WARNING]
> A cache hit skips the probe and does not reauthorize the source. Scope keys to the tenant and change them whenever the bytes or object version changes. Your application controls access, eviction and freshness. Ordinary exports still probe their staged inputs.

### Querying Frames and Packets {#query-frames-and-packets}

To inspect keyframes around a point in the video, choose a stream, reading interval and fields. The result includes the requested bounds and raw FFprobe output.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$query = $media->probeQuery()
    ->selectStreams('v:0')
    ->keyframes()
    ->readInterval(12, 5)
    ->entries(['frame' => ['pts_time', 'key_frame', 'pict_type']])
    ->limits(outputBytes: 4194304, timeout: 30)
    ->get();

$query->frames();
$query->bounds();
$query->toArray();
```

```rust [Laravel Rust]
let query = media.probe_query()
    .select_streams("v:0")
    .keyframes()
    .read_interval(12.0, 5.0)
    .entries([("frame", ["pts_time", "key_frame", "pict_type"])])
    .limits(4 * 1024 * 1024, 30.0)
    .get()?;

let frames = query.frames();
let bounds = query.bounds();
let json = query.as_json();
```

```go [Laravel Go]
# import (
# 	"time"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
query, err := media.ProbeQuery().
	SelectStreams("v:0").
	Keyframes().
	ReadInterval(12, 5).
	Entries("frame", "pts_time", "key_frame", "pict_type").
	Limits(4<<20, 30*time.Second).
	Get()
if err != nil {
	return err
}

frames := query.Frames()
bounds, _ := query.Bounds()
json := query.JSON()
# 	_, _, _ = frames, bounds, json
# 	return nil
# }
```

:::

You may instead limit a packet query by packet count. The following query counts audio packets starting near the two-second mark.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$packets = $media->probeQuery()
    ->selectStreams('a:0')
    ->packets()
    ->readPackets(100, start: 2)
    ->countPackets()
    ->get();
```

```rust [Laravel Rust]
let packets = media.probe_query()
    .select_streams("a:0")
    .packets()
    .read_packets_from(100, 2.0)
    .count_packets()
    .get()?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
packets, err := media.ProbeQuery().
	SelectStreams("a:0").
	Packets().
	ReadPackets(100, 2).
	CountPackets().
	Get()
# 	_ = packets
# 	return err
# }
```

:::

The default query reads the first 10 seconds. FFprobe seeks approximately, and a packet count limits packets rather than decoded frames. PHP returns `Metadata` from a full probe and `ProbeResult` from a query. Rust and Go use `ProbeResult` for both.

| Limit | Default | Maximum |
| --- | --- | --- |
| Read interval | 10 seconds | 300 seconds |
| Packet count, when selected | Set by the caller | 100,000 packets |
| Output | 4 MiB | 16 MiB |
| Cumulative timeout | 30 seconds | 120 seconds |

The engine's process limits and the input's staging, transport and credential-redaction rules still apply.

## Hardware Acceleration {#hardware-acceleration}

To decode on a GPU, choose the hardware accelerator, optionally with a device and the format of the decoded frames, and pick a compatible encoder. PHP and Go name the method `hardwareDecoding` and `HardwareDecoding`, and Rust names it `hardware_decoding`. This example decodes and encodes on CUDA while copying the audio.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$gpuInput = FFMpeg::disk('uploads')
    ->open('lesson.mp4')
    ->hardwareDecoding('cuda', device: '0', outputFormat: 'cuda');

$gpuInput->export()
    ->video('h264_nvenc')
    ->audio('copy')
    ->save('gpu.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::HardwareDecoding;
use laravel_ffmpeg::laravel::DiskPath;

let source = DiskPath::new("uploads", "lesson.mp4")?;
let destination = DiskPath::new("uploads", "gpu.mp4")?;
ffmpeg.execute(&source, &destination, |media, target| {
    let gpu = media.clone().hardware_decoding(
        HardwareDecoding::new("cuda").device("0").output_format("cuda"),
    )?;
    gpu.export()
        .video("h264_nvenc")
        .audio("copy")
        .save(target)
}).await?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
source, err := ffmpeg.NewDiskPath("uploads", "lesson.mp4")
if err != nil {
	return err
}
destination, err := ffmpeg.NewDiskPath("uploads", "gpu.mp4")
if err != nil {
	return err
}

_, err = ffmpeg.From(ctx).Execute(ctx, source, destination, func(media *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
	gpu, err := media.HardwareDecoding(
		ffmpeg.NewHardwareDecoding("cuda").Device("0").OutputFormat("cuda"),
	)
	if err != nil {
		return nil, err
	}

	return gpu.Export().
		Video("h264_nvenc").
		Audio("copy").
		Save(target)
})
# 	return err
# }
```

:::

The accepted accelerators are `cuda`, `vaapi`, `qsv`, `vulkan`, `videotoolbox`, `d3d11va` and `dxva2`. The `auto` setting is rejected. Filters that expect CPU frames may need an explicit hardware download and format conversion.

> [!NOTE]
> Hardware decoding requires a compatible device, decoder, encoder and FFmpeg build. This CUDA example requires an NVIDIA device. There is no automatic CPU fallback.

## Capturing Camera Snapshots {#capturing-camera-snapshots}

To publish the current frame from an RTSP camera, select the transport and a positive timeout of up to 300 seconds. Use `tcp` or `udp`.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::openRtsp(config('services.camera.url'), transport: 'tcp', timeout: 10)
    ->frame()
    ->resize(width: 640)
    ->toDisk('images')
    ->save('camera.jpg');
```

```rust [Laravel Rust]
use std::time::Duration;

let camera_url = std::env::var("CAMERA_URL")?;
let camera = ffmpeg.engine().open_rtsp(&camera_url, "tcp", Duration::from_secs(10))?;
let jpeg = laravel::task::spawn_blocking(move || {
    camera.frame(0.0)
        .width(640)
        .get()
}).await??;

laravel::storage::disk("images")?.put("camera.jpg", jpeg.as_slice()).await?;
```

```go [Laravel Go]
# import (
# 	"context"
# 	"os"
# 	"time"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/storage"
# )
#
# func _(ctx context.Context) error {
camera, err := ffmpeg.From(ctx).Engine().OpenRTSP(os.Getenv("CAMERA_URL"), "tcp", 10*time.Second)
if err != nil {
	return err
}

jpeg, err := camera.Frame(0).
	Width(640).
	Get()
if err != nil {
	return err
}

return storage.Use("images").Put(ctx, "camera.jpg", jpeg)
# }
```

:::

PHP's `openRtsp` returns an `RtspCamera` and captures a private PNG before applying image filters. Rust's `frame(0.0)` requests the current frame. The `get` method returns JPEG bytes ready to write to the disk. Go's `Frame(0)` and `Get` do the same.

> [!WARNING]
> Take camera URLs from trusted configuration. Limit reachable hosts and protect camera credentials, which may appear in process arguments.

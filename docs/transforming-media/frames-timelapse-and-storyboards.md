# Frames, Timelapses, and Storyboards

You may save a single video frame as an image, sample a sequence, or combine thumbnails into a storyboard. These images use square pixels. Anamorphic footage is resized to its display aspect ratio before extraction because image viewers ignore the video's pixel aspect ratio.

## Extracting Frames {#extracting-frames}

This example saves a poster from 12.5 seconds into a video on the built-in `local` disk. With the default disk configuration, you will find the image at `storage/app/private/posters/lesson.jpg`. In Rust, `ffmpeg` is an injected `MediaService` and `source` is a reference to the video's `DiskPath`. In Go, `source` is the video's `ffmpeg.DiskPath`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->frame(at: 12.5)
    ->resize(width: 640)
    ->toDisk('local')
    ->save('posters/lesson.jpg');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let poster = DiskPath::new("local", "posters/lesson.jpg")?;
ffmpeg.execute(source, &poster, |media, target| {
    media.frame(12.5)
        .width(640)
        .save(target)
}).await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Poster(ctx context.Context, source ffmpeg.DiskPath) error {
	poster, err := ffmpeg.NewDiskPath("local", "posters/lesson.jpg")
	if err != nil {
		return err
	}

	_, err = ffmpeg.From(ctx).Execute(ctx, source, poster, func(media *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
		return media.Frame(12.5).
			Width(640).
			Save(target)
	})

	return err
}
```

:::

For an in-memory JPEG, call `get` on the frame builder. A JPEG quality scale of 3 preserves more detail than 20. Rust and Go accept 1 through 31 and report an error if you set JPEG quality on a PNG. The handler can return the bytes as a download without creating a file on your application disk.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$bytes = $media->frame(at: 12.5)
    ->outputOptions(['-q:v', '3'])
    ->get();

return response($bytes, 200, [
    'Content-Type' => 'image/jpeg',
    'Content-Disposition' => 'attachment; filename="poster.jpg"',
]);
```

```rust [Laravel Rust]
let staged = ffmpeg.open(source).await?;
let bytes = laravel::task::spawn_blocking(move || staged.frame(12.5).quality(3).get()).await??;
let download = laravel::http::Download::new("poster.jpg", bytes).content_type("image/jpeg");
// Return Ok(download) from a handler returning laravel::Result<laravel::http::Download>.
```

```go [Laravel Go]
# import (
# 	"bytes"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/web"
# )
#
func DownloadPoster(r *web.Request) *web.Response {
	source, err := ffmpeg.NewDiskPath("videos", "lesson.mp4")
	if err != nil {
		return web.Fail(err)
	}

	staged, err := ffmpeg.From(r).Open(r, source)
	if err != nil {
		return web.Fail(err)
	}
	defer staged.Close()

	jpeg, err := staged.Frame(12.5).Quality(3).Get()
	if err != nil {
		return web.Fail(err)
	}

	return web.Attachment("poster.jpg", bytes.NewReader(jpeg)).
		WithHeader("Content-Type", "image/jpeg")
}
```

:::

PHP rejects a frame time or GIF clip start at or beyond a known source duration with a `MediaException` in the `duration` category. Rust returns `Error::Invalid` for that range on a local or staged source. In Rust, a timestamp in the last frame interval of a local or staged constant-frame-rate video returns that final frame. For example, on a one-second, 24 fps clip, you can capture the last frame at 0.99 seconds. On PHP revisions before the final-frame fix, request the last frame’s presentation timestamp to avoid seeking past it. A queued Rust `ExportOperation::Frame` accepts a timestamp and an optional exact size. The native frame builder also supports width-only scaling and retrieving JPEG bytes. Go returns an error of kind `ffmpeg.ErrInvalid` for the same range and captures the same final frame. Its queued `ffmpeg.FrameOperation` takes the timestamp in `At` and an optional exact size.

### Sampling a Sequence {#sampling-a-sequence}

To extract thumbnails at regular intervals, you may supply the interval in seconds and a filename pattern with one integer placeholder.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->frames(every: 2)
    ->resize(width: 320)
    ->outputOptions(['-q:v', '3']) // JPEG quality.
    ->save('frames/frame-%05d.jpg');
```

```rust [Laravel Rust]
use laravel_ffmpeg::transforms::FrameSampling;

media.frames(FrameSampling::Every(2.0))
    .width(320)
    .quality(3)
    .save("frames/frame-%05d.jpg")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Frames(ffmpeg.EverySeconds(2)).
	Width(320).
	Quality(3).
	Save("frames/frame-%05d.jpg")
# 	_ = result
# 	return err
# }
```

:::

To extract an evenly spaced count instead, you may supply the number of frames.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->frames(count: 10)
    ->save('frames/frame-%05d.png');
```

```rust [Laravel Rust]
use laravel_ffmpeg::transforms::FrameSampling;

media.frames(FrameSampling::Count(10))
    .save("frames/frame-%05d.png")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Frames(ffmpeg.FrameCount(10)).
	Save("frames/frame-%05d.png")
# 	_ = result
# 	return err
# }
```

:::

The local Rust frame-sequence example runs on a blocking worker and returns every generated path through `ExportResult::files`. In Go, the `Files` field of the `*ffmpeg.ExportResult` lists them. You may run that builder inside an application job to defer sequence extraction.

## Building a Timelapse {#building-a-timelapse}

The numbered-image input reads contiguous PNG or JPEG files. These examples read 90 images starting at frame 1 and encode them at 30000/1001 frames per second.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::disk('images')
    ->openSequence('frame-%04d.png', count: 90, framerate: '30000/1001', start: 1)
    ->export()
    ->video('libx264')
    ->save('timelapse.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;
use laravel_ffmpeg::Workspace;

let sequence = ffmpeg.open_sequence(
    &DiskPath::new("images", "frame-%04d.png")?,
    90, "30000/1001", 1,
).await?;
let work = Workspace::new(ffmpeg.engine())?;
let movie = work.path().join("timelapse.mp4");
let target = movie.clone();
let files = laravel::task::spawn_blocking(move || {
    sequence.export()
        .video("libx264")
        .save(target)
}).await??;
ffmpeg.publish(&movie, &files, &DiskPath::new("images", "timelapse.mp4")?).await?;
```

```go [Laravel Go]
# import (
# 	"context"
# 	"path/filepath"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
service := ffmpeg.From(ctx)

pattern, err := ffmpeg.NewDiskPath("images", "frame-%04d.png")
if err != nil {
	return err
}
sequence, err := service.OpenSequence(ctx, pattern, 90, "30000/1001", 1)
if err != nil {
	return err
}

work, err := ffmpeg.NewWorkspace(service.Engine())
if err != nil {
	return err
}
defer work.Close()

movie := filepath.Join(work.Path(), "timelapse.mp4")
files, err := sequence.Export().
	Video("libx264").
	Save(movie)
if err != nil {
	return err
}

destination, err := ffmpeg.NewDiskPath("images", "timelapse.mp4")
if err != nil {
	return err
}
_, err = service.Publish(ctx, movie, files, destination)
# 	return err
# }
```

:::

PHP saves to the input disk by default. In Rust and Go, `open_sequence` and `OpenSequence` return prepared media. This example keeps the workspace alive until `publish` finishes copying the encoded video to the images disk. The Go example removes its workspace with `Close` once `Publish` returns.

## Building a Storyboard {#building-a-storyboard}

A storyboard packs thumbnail images into sheets and writes WebVTT cues with their positions. You may put the sheets and the cue file in sibling directories on the same disk.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->storyboard(every: 5, columns: 5, rows: 3, margin: 2, padding: 1)
    ->resize(width: 160)
    ->vtt('cues/lesson.vtt')
    ->toDisk('images')
    ->save('sheets/lesson-%03d.jpg');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let sheets = DiskPath::new("images", "sheets/lesson-%03d.jpg")?;
let cues = DiskPath::new("images", "cues/lesson.vtt")?;
let receipt = ffmpeg.storyboard(source, &sheets, &cues, 5.0, |board| {
    board.grid(5, 3)
        .spacing(2, 1)
        .width(160)
}).await?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context, source ffmpeg.DiskPath) error {
sheets, err := ffmpeg.NewDiskPath("images", "sheets/lesson-%03d.jpg")
if err != nil {
	return err
}
cues, err := ffmpeg.NewDiskPath("images", "cues/lesson.vtt")
if err != nil {
	return err
}

receipt, err := ffmpeg.From(ctx).Storyboard(ctx, source, sheets, cues, 5, func(board *ffmpeg.Storyboard) *ffmpeg.Storyboard {
	return board.Grid(5, 3).
		Spacing(2, 1).
		Width(160)
})
# 	_ = receipt
# 	return err
# }
```

:::

The default grid is five columns by five rows with zero margin and padding. Each tile uses the frame nearest the middle of its interval. The first tile above is near 2.5 seconds. The final tile shows the last available frame when the video ends before the midpoint.

The Rust and Go services publish the sheets before the VTT and return their keys in publication order. Choose a fresh sheet prefix to keep existing cue references playable while you replace a storyboard. A queued `ExportOperation::Storyboard` in Rust or `ffmpeg.StoryboardOperation` in Go accepts the interval, grid and exact tile size and writes the sheets beneath the destination VTT directory.

## Rendering a Waveform {#rendering-a-waveform}

You may render a waveform as a PNG. A named color or an RGB or RGBA hex value with a `#` or `0x` prefix selects a color. PHP accepts one color or a list and treats a single string as one color. Rust accepts an iterable of colors. Go's `Colors` method accepts one or more.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->waveform(width: 800, height: 120, colors: 'blue')
    ->clip(2, duration: 10)
    ->save('waveform.png');
```

```rust [Laravel Rust]
media.waveform(800, 120)
    .colors(["blue"])
    .clip(2.0, Some(10.0))
    .save("waveform.png")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Waveform(800, 120).
	Colors("blue").
	Clip(2, new(10.0)).
	Save("waveform.png")
# 	_ = result
# 	return err
# }
```

:::

The Rust `Waveform` queue operation and Go's `ffmpeg.WaveformOperation` accept a canvas size. PHP defaults to a 640 by 120 image. Rust and Go require both dimensions. Both builders default to blue. The local builder also accepts clips and colors. Run its synchronous render on a blocking worker. For sample values you may draw yourself, see [Waveform Peaks Data](/transforming-media/waveform-peaks-data).

## Creating Videos From Images {#creating-videos-from-images}

The still builder turns a PNG or JPEG into a video, such as a title card. Its default encoder is H.264 with the `yuv420p` pixel format.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::disk('images')
    ->open('title.png')
    ->still(duration: 5, frameRate: 25)
    ->resize(width: 1280)
    ->toDisk('videos')
    ->save('title.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let image = DiskPath::new("images", "title.png")?;
let video = DiskPath::new("videos", "title.mp4")?;
ffmpeg.execute(&image, &video, |media, target| {
    media.still(5.0, 25)
        .width(1280)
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
image, err := ffmpeg.NewDiskPath("images", "title.png")
if err != nil {
	return err
}
video, err := ffmpeg.NewDiskPath("videos", "title.mp4")
if err != nil {
	return err
}

_, err = ffmpeg.From(ctx).Execute(ctx, image, video, func(media *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
	return media.Still(5, 25).
		Width(1280).
		Save(target)
})
# 	return err
# }
```

:::

The image may come from a disk or a downloaded URL. A still accepts no input options. PHP defaults to 25 frames per second. Rust and Go require an explicit frame rate. The frame rate is an integer from 1 to 240, and rounding to whole frames affects the duration. Resize or crop odd dimensions for an encoder that requires an even frame size.

Both builders offer video encoding, geometry and filters. A still has one image and no audio track, so it has no audio, clipping or extra-input settings. PHP also provides metadata and disk publication methods on the builder. Rust publishes through `MediaService::execute` here, and Go through `Execute`. For a queued title card, `TransformRecipe::Still` in Rust and `ffmpeg.NewStillTransform` in Go carry a frame rate, duration, optional exact size and video encoder settings.

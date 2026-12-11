# Adding a Watermark

You may overlay a PNG, JPEG or GIF on a video. The default mark appears at its original size in the bottom-right corner. Marks are drawn after the output's video filters.

## Positioning a Watermark {#positioning-a-watermark}

This example places a 160-pixel-wide logo inside the lower-right corner of a lesson. PHP configures a `Watermark` in a closure. Rust and Go use a named-disk `Overlay` in a `CompositionPlan`.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Watermark;

// $media is an opened video on a Laravel disk.
$logo = FFMpeg::disk('assets')
    ->open('logo.png');

$media->export()
    ->resize(width: 1280)
    ->watermark($logo, fn (Watermark $watermark) => $watermark
        ->right(20)
        ->bottom(15)
        ->size(width: 160)
        ->opacity(0.8))
    ->video('libx264')
    ->audio('copy')
    ->toDisk('videos')
    ->save('branded.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::export::Output;
use laravel_ffmpeg::laravel::{DiskPath, composition_recipe::{
    CompositionPlan, Edge, Overlay,
}};

let logo = Overlay {
    horizontal: Edge::Far(20),
    vertical: Edge::Far(15),
    size: Some((Some(160), None)),
    opacity: 0.8,
    ..Overlay::new(DiskPath::new("assets", "logo.png")?)
};
let output = Output::default()
    .width(1280)
    .video("libx264")
    .audio("copy")
    .to_disk("videos", "branded.mp4")?;
let source = DiskPath::new("uploads", "lesson.mp4")?;
let plan = CompositionPlan::new(source)
    .watermark(logo)
    .output(output);
plan.run().await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Brand(ctx context.Context) (*ffmpeg.DiskExportResult, error) {
	image, err := ffmpeg.NewDiskPath("assets", "logo.png")
	if err != nil {
		return nil, err
	}
	source, err := ffmpeg.NewDiskPath("uploads", "lesson.mp4")
	if err != nil {
		return nil, err
	}

	logo := ffmpeg.NewOverlay(image).ScaledTo(160, 0)
	logo.Horizontal = ffmpeg.Far(20)
	logo.Vertical = ffmpeg.Far(15)
	logo.Opacity = 0.8

	output, err := ffmpeg.NewOutput().
		Width(1280).
		Video("libx264").
		Audio("copy").
		ToDisk("videos", "branded.mp4")
	if err != nil {
		return nil, err
	}

	return ffmpeg.NewCompositionPlan(source).
		Watermark(logo).
		Output(output).
		Run(ctx)
}
```

:::

The PHP `center` method centers each axis without a pinned edge. Pinning opposite edges raises an exception. An `Overlay` in Rust or Go takes one `Edge` per axis, such as `ffmpeg.Far(20)` in Go. Rust sets the size in the `size` field. In Go, `ScaledTo` returns the overlay at the given size, and a `0` dimension keeps the aspect ratio. The local `Watermark` builders of Rust and Go use the last position setter on each axis. Call `center` before an edge setter to center only the other axis.

You may add multiple marks by calling `watermark` again. Both packages support multiple outputs, HLS variants and images staged from other disks. The video requires encoding. For custom maps, graphs or additional inputs, see [Custom Filter Graphs](/transforming-media/compose-multiple-inputs-and-outputs#custom-filter-graphs).

A Rust or Go composition retains the disk keys for its media and image. You may run it with `run` or send it to a worker with `queue`. In Go, call `Run` or `Queue`.

## Editing the Watermark Image {#editing-the-watermark-image}

You may apply grayscale, blur, sharpen, rotation, cropping or horizontal and vertical flips to a watermark. Cropping takes both the x and y offsets. These examples apply grayscale and blur before drawing the image.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $media is an opened video on a Laravel disk.
$logo = FFMpeg::disk('assets')
    ->open('logo.png');

$media->export()
    ->watermark($logo, fn (Watermark $watermark) => $watermark
        ->right(25)
        ->bottom(25)
        ->size(width: 100)
        ->grayscale()
        ->blur(10))
    ->video('libx264')
    ->save('branded.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::export::Watermark;

let logo = ffmpeg.open_disk("assets", "logo.png").await?;
let mark = Watermark::default()
    .right(25)
    .bottom(25)
    .grayscale()
    .blur(10)
    .size(Some(100), None);

let media = media.clone();
laravel::task::spawn_blocking(move || {
    media.export()
        .watermark(logo.media, mark)
        .video("libx264")
        .save("branded.mp4")
}).await??;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context, media *ffmpeg.Media) error {
logo, err := ffmpeg.From(ctx).OpenDisk(ctx, "assets", "logo.png")
if err != nil {
	return err
}
defer logo.Close()

mark := ffmpeg.NewWatermark().
	Right(25).
	Bottom(25).
	Grayscale().
	Blur(10).
	Size(100, 0)

result, err := media.Export().
	Watermark(logo.Media, mark).
	Video("libx264").
	Save("branded.mp4")
# 	_ = result
# 	return err
# }
```

:::

PHP applies pixel edits in registration order to a private copy of the image with `intervention/image`. Edits use the original image's pixels. Placement and sizing use output pixels, and opacity controls the final overlay. See [Laravel Images](https://laravel.com/docs/13.x/images).

Rust and Go perform the edits with FFmpeg. Go's `Size` method computes a dimension you pass as `0`. Image filters and sizing run in registration order, so the example applies the blur before the resize. The portable `Overlay` recipe carries position, size, opacity and looping. You may prepare the edited image separately before queuing it.

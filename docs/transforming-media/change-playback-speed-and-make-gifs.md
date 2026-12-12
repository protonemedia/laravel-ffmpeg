# Changing Playback Speed and Making GIFs

Playback speed changes the duration of a clip while preserving audio pitch. GIF previews use a separate builder that selects the first video stream and omits audio.

## Changing Playback Speed {#changing-playback-speed}

You may use a finite positive factor to speed up or slow down an opened recording. The local Rust example runs on a blocking worker. In Go, `media` is an opened `*ffmpeg.Media`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->speed(2)
    ->save('double-speed.mp4');

$media->speed(0.5)
    ->save('half-speed.mp4');
```

```rust [Laravel Rust]
media.speed(2.0)
    .save("double-speed.mp4")?;

media.speed(0.5)
    .save("half-speed.mp4")?;
```

```go [Laravel Go]
package lessons

import ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"

func Retime(media *ffmpeg.Media) error {
	if _, err := media.Speed(2).Save("double-speed.mp4"); err != nil {
		return err
	}

	_, err := media.Speed(0.5).Save("half-speed.mp4")

	return err
}
```

:::

Audio streams must have a known nonnegative start time. A source with video also needs zero container and video start times. Existing audio delays scale with the factor. An audio-only source loses its initial offset.

Speed accepts audio and video stream selections and requires at least one selected stream. It encodes the result into a single output. Input options, clipping, custom graphs and watermarks are unavailable. To retime one part of a recording, export that clip first. Rust also accepts a named-disk `ExportPlan` with `TransformRecipe::speed` in `ExportOperation::Transform` for a queued export. In Go, pass `ffmpeg.NewSpeedTransform` in an `ffmpeg.TransformOperation`.

## Making a GIF {#making-a-gif}

To create a looping preview, you may clip the source before palette generation. The Rust example receives the source disk key and an injected media service. The Go example receives the source's `ffmpeg.DiskPath`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->gif(width: 480, frameRate: 12, loop: true)
    ->clip(4, duration: 3)
    ->toDisk('images')
    ->save('preview.gif');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

ffmpeg.execute(source, &DiskPath::new("images", "preview.gif")?, |media, target| {
    media.gif(480, 12.0)
        .loops(0)
        .clip(4.0, Some(3.0))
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
# func _(ctx context.Context, source ffmpeg.DiskPath) error {
preview, err := ffmpeg.NewDiskPath("images", "preview.gif")
if err != nil {
	return err
}

_, err = ffmpeg.From(ctx).Execute(ctx, source, preview, func(media *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
	return media.Gif(480, 12).
		Loops(0).
		Clip(4, new(3.0)).
		Save(target)
})
# 	return err
# }
```

:::

PHP defaults to a width of 480 and 12 frames per second. Rust and Go take both as arguments. The default GIF repeats indefinitely. In PHP, `loop: false` plays the preview once and `loops: 3` requests three repeats after the first play. Rust and Go take FFmpeg's loop count. Set it to `0` for unlimited repeats, `-1` for one play, or `3` for three repeats.

The GIF builder owns the palette and output format. It takes no custom maps, graphs, extra inputs or outputs, audio settings, encoders or raw output options. Rust's queued `Gif` operation and Go's `ffmpeg.GifOperation` accept the width and frame rate. The immediate builder also supplies the clip and loop settings.

> [!NOTE]
> Palette generation and encoding read a private lossless intermediate file. Short clips and smaller images reduce temporary disk use and processing time.

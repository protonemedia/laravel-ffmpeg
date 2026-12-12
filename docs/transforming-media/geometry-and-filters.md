# Geometry and Filters

You may crop, rotate, resize, and apply filters to an opened video with the export builder. Filters run in the order you add them. Operations that build their own graph, such as audio mixing, describe their filter order on their own pages.

## Framing a Video {#framing-a-video}

Both examples crop the video before rotating it onto a portrait canvas. Here `$media` and `media` are opened media sources. The local Rust exports run on a blocking worker. In Go, `media` is an opened `*ffmpeg.Media`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->video('libx264')
    ->audio('copy')
    ->crop(1280, 720, x: 40, y: 20)
    ->rotate(90)
    ->pad(800, 1280, background: 'black')
    ->save('portrait.mp4');
```

```rust [Laravel Rust]
media.export()
    .video("libx264")
    .audio("copy")
    .crop(1280, 720, Some(40), Some(20))
    .rotate(90)
    .pad(800, 1280, None, None, "black")
    .save("portrait.mp4")?;
```

```go [Laravel Go]
package lessons

import ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"

func Portrait(media *ffmpeg.Media) (*ffmpeg.ExportResult, error) {
	return media.Export().
		Video("libx264").
		Audio("copy").
		Crop(1280, 720, new(40), new(20)).
		Rotate(90).
		Pad(800, 1280, nil, nil, "black").
		Save("portrait.mp4")
}
```

:::

Crop and pad center the picture by default. You may set either offset explicitly. Rotation takes clockwise quarter turns or their negative equivalents and runs after FFmpeg applies the input's rotation metadata.

### Fitting the Canvas {#fitting-the-canvas}

To fit the entire picture inside a rectangle, you may use `contain`. It fills the remaining space with the background color and produces square pixels. This is the same fit offered by [Laravel Images](https://laravel.com/docs/13.x/images).

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->contain(1280, 720, background: 'black')
    ->video('libx264')
    ->save('contained.mp4');
```

```rust [Laravel Rust]
media.export()
    .contain(1280, 720, "black")
    .video("libx264")
    .save("contained.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Contain(1280, 720, "black").
	Video("libx264").
	Save("contained.mp4")
# 	_ = result
# 	return err
# }
```

:::

The `cover` method fills the same rectangle with a centered crop. It also produces square pixels.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->cover(1280, 720) // Center crop.
    ->video('libx264')
    ->save('covered.mp4');
```

```rust [Laravel Rust]
media.export()
    .cover(1280, 720)
    .video("libx264")
    .save("covered.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Cover(1280, 720).
	Video("libx264").
	Save("covered.mp4")
# 	_ = result
# 	return err
# }
```

:::

### Choosing Dimensions {#choosing-dimensions}

One resize dimension preserves the display aspect ratio. Two dimensions stretch the image to the requested size. Resize, crop, and pad require positive even dimensions. FFmpeg checks constraints that depend on the source.

In Rust, `media.export().resize(640, 360)` and `media.frame(1.0).resize(640, 360)` accept the same arguments. Pass `None` for one dimension to compute it, or use `width` or `height`. Go's `Resize` method computes a dimension you pass as `0`, and `Width` and `Height` do the same.

For example, the default `libx264` pixel format needs even dimensions. You may scale a 1081 by 607 input to an even width and let FFmpeg calculate the height.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->resize(width: 1080)
    ->video('libx264')
    ->save('even.mp4');
```

```rust [Laravel Rust]
media.export()
    .width(1080)
    .video("libx264")
    .save("even.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Width(1080).
	Video("libx264").
	Save("even.mp4")
# 	_ = result
# 	return err
# }
```

:::

In Rust and Go, use `scale_down` or `ScaleDown` when a preset specifies a maximum resolution. It fits the picture inside the bounds, rounds to even dimensions, and leaves smaller square-pixel sources at their original even size. For example, a 640 × 360 clip stays 640 × 360 under a 720p limit. A 1920 × 1080 clip becomes 1280 × 720.

::: code-group

```rust [Laravel Rust]
media.export()
    .scale_down(1280, 720)
    .video("libx264")
    .save("preview.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	ScaleDown(1280, 720).
	Video("libx264").
	Save("preview.mp4")
# 	_ = result
# 	return err
# }
```

:::

The same method is available on frame and other transform builders. Use `contain` for a padded canvas of an exact size.

PHP reports an encoder dimension failure in the `dimensions` category. Rust returns `Error::Invalid` for invalid explicit dimensions and `Error::Process` with FFmpeg's diagnostics for an encoder failure. Go returns errors of kind `ffmpeg.ErrInvalid` and `ffmpeg.ErrProcess` in the same cases.

FFprobe reports the encoded dimensions. Sizing uses the autorotated display, so a portrait recording stays portrait when you set its height.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->resize(height: 1920)
    ->video('libx264')
    ->audio('copy')
    ->save('portrait-height.mp4');
```

```rust [Laravel Rust]
media.export()
    .height(1920)
    .video("libx264")
    .audio("copy")
    .save("portrait-height.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Height(1920).
	Video("libx264").
	Audio("copy").
	Save("portrait-height.mp4")
# 	_ = result
# 	return err
# }
```

:::

For an exact portrait canvas, you may fit the recording within both dimensions.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->contain(1080, 1920) // Exact portrait canvas.
    ->video('libx264')
    ->audio('copy')
    ->save('portrait-canvas.mp4');
```

```rust [Laravel Rust]
media.export()
    .contain(1080, 1920, "black")
    .video("libx264")
    .audio("copy")
    .save("portrait-canvas.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Contain(1080, 1920, "black").
	Video("libx264").
	Audio("copy").
	Save("portrait-canvas.mp4")
# 	_ = result
# 	return err
# }
```

:::

## Video and Audio Filters {#video-and-audio-filters}

This treatment deinterlaces a clip, changes its frame rate and fades both its picture and sound.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->video('libx264')
    ->audio('aac')
    ->deinterlace() // Before resizing; mode: 'field' gives a frame per field.
    ->frameRate('30000/1001')
    ->flipHorizontally()
    ->grayscale()
    ->volume(0.5) // Linear multiplier; zero mutes.
    ->delayAudio(0.25)
    ->fadeIn(1)
    ->fadeOut(1, start: 9)
    ->save('treated.mp4');
```

```rust [Laravel Rust]
media.export()
    .video("libx264")
    .audio("aac")
    .deinterlace("frame", "auto", true)
    .frame_rate("30000/1001")
    .flip_horizontally()
    .grayscale()
    .volume(0.5)
    .delay_audio(0.25)
    .fade_in(1.0, 0.0, true, true)
    .fade_out(1.0, 9.0, true, true)
    .save("treated.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("libx264").
	Audio("aac").
	Deinterlace("frame", "auto", true).
	FrameRate("30000/1001").
	FlipHorizontally().
	Grayscale().
	Volume(0.5).
	DelayAudio(0.25).
	FadeIn(1, 0, true, true).
	FadeOut(1, 9, true, true).
	Save("treated.mp4")
# 	_ = result
# 	return err
# }
```

:::

Frame rate conversion drops or duplicates frames while preserving playback speed. Deinterlacing in `field` mode produces a frame per field. You may flip either axis with the horizontal or vertical flip helper. The vertical helpers are `flipVertically` in PHP, `flip_vertically` in Rust, and `FlipVertically` in Go. A volume of zero mutes the audio. Audio delay inserts silence on every channel.

PHP applies fades to both streams by default. Pass `video: false` or `audio: false` to select one. In Rust and Go, the final two fade arguments select video and audio, in that order. Each filtered stream requires an encoder.

### FFmpeg Expressions {#ffmpeg-expressions}

You may pass a trusted FFmpeg expression to either stream's filter chain.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$media->export()
    ->videoFilter('hqdn3d')
    ->audioFilter('highpass=f=200')
    ->video('libx264')
    ->audio('aac')
    ->save('filtered.mp4');
```

```rust [Laravel Rust]
media.export()
    .video_filter("hqdn3d")
    .audio_filter("highpass=f=200")
    .video("libx264")
    .audio("aac")
    .save("filtered.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	VideoFilter("hqdn3d").
	AudioFilter("highpass=f=200").
	Video("libx264").
	Audio("aac").
	Save("filtered.mp4")
# 	_ = result
# 	return err
# }
```

:::

A long chain of `drawbox` filters may exceed the operating system's argument limit. Both packages stage a filter argument longer than 16 KiB in a private file. The `inspect` method still shows the expression. Rust and Go queue recipes accept self-contained filters from an allowlist. It includes `highpass`. The `hqdn3d` example uses the local builder.

> [!WARNING]
> Treat raw filter expressions as trusted application code. Accepting untrusted media does not make arbitrary filter input safe.

## Captions and Literal Text {#captions-and-literal-text}

To draw text and burn subtitles, you may supply the font and subtitle files from an assets disk. The packages stage these resources privately, and punctuation in the caption is drawn literally. Your FFmpeg build needs the `drawtext` and `subtitles` filters.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $media is an opened video on a Laravel disk.
$font = FFMpeg::disk('assets')
    ->open('Brand.ttf');

$captions = FFMpeg::disk('assets')
    ->open('captions.srt');

$media->export()
    ->drawText('100%: café [literal]', $font, size: 24, x: 12, y: 18)
    ->burnSubtitles($captions)
    ->video('libx264')
    ->audio('copy')
    ->save('captioned.mp4');
```

```rust [Laravel Rust]
let font = ffmpeg.open_disk("assets", "Brand.ttf").await?;
let captions = ffmpeg.open_disk("assets", "captions.srt").await?;

let media = media.clone();
laravel::task::spawn_blocking(move || {
    media.export()
        .draw_text("100%: café [literal]", font.path(), 24, 12, 18, "white")
        .burn_subtitles(captions.path())
        .video("libx264")
        .audio("copy")
        .save("captioned.mp4")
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
service := ffmpeg.From(ctx)

font, err := service.OpenDisk(ctx, "assets", "Brand.ttf")
if err != nil {
	return err
}
defer font.Close()

captions, err := service.OpenDisk(ctx, "assets", "captions.srt")
if err != nil {
	return err
}
defer captions.Close()

result, err := media.Export().
	DrawText("100%: café [literal]", font.Path(), 24, 12, 18, "white").
	BurnSubtitles(captions.Path()).
	Video("libx264").
	Audio("copy").
	Save("captioned.mp4")
# 	_ = result
# 	return err
# }
```

:::

The Rust example uses an injected `MediaService` named `ffmpeg`. Its local builder saves to a filesystem path. `MediaService::execute` runs a builder on the blocking pool and publishes to a named disk. `MediaService::queue` accepts a serializable export plan. For queued fonts and subtitles, attach the disk resources to a `CompositionPlan` and use the `DrawText` and `BurnSubtitles` resource filters.

The Go example stages the font and subtitles with `OpenDisk` and removes the copies with `Close` once the export returns. The `Execute` method of `ffmpeg.From(ctx)` publishes a local builder's result to a named disk, and `Queue` accepts a serializable export plan. For queued fonts and subtitles, use `ffmpeg.DrawTextFilter` and `ffmpeg.BurnSubtitlesFilter` on a `CompositionPlan`.

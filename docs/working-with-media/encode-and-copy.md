# Encoding and Copying

An export reads the source, applies the settings you choose and publishes the finished file. Each export starts with its own settings.

## Encoding on Laravel Disks

To encode a lesson on your application's default disk, give the export a new key on that disk.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$result = FFMpeg::open('lesson.mov')
    ->export()
    ->video('libx264', crf: 23)
    ->audio('aac')
    ->save('encoded/lesson.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let result = Ffmpeg::from_default("lesson.mov")?
    .video("libx264")
    .crf(23.0)
    .audio("aac")
    .to("encoded/lesson.mp4")?
    .run().await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Encode(ctx context.Context) (*ffmpeg.DiskExportResult, error) {
	export, err := ffmpeg.From(ctx).FromDefault(ctx, "lesson.mov").
		Encode(func(o *ffmpeg.Output) *ffmpeg.Output {
			return o.Video("libx264").CRF(23).Audio("aac")
		}).
		To("encoded/lesson.mp4")
	if err != nil {
		return nil, err
	}

	return export.Run(ctx)
}
```

:::

You may also read from one disk and publish to another. This example writes a private MP4 to the `videos` disk.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$media = FFMpeg::disk('uploads')
    ->open('lesson.mov');

$result = $media->export()
    ->video('libx264', crf: 23, preset: 'medium')
    ->audio('aac', bitrate: '128k')
    ->resize(width: 1280)
    ->toDisk('videos', ['visibility' => 'private'])
    ->save('lesson.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let result = Ffmpeg::from_disk("uploads", "lesson.mov")?
    .video("libx264")
    .crf(23.0)
    .preset("medium")
    .audio("aac")
    .audio_bitrate("128k")
    .width(1280)
    .to_disk("videos", "lesson.mp4")?
    .run().await?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
export, err := ffmpeg.From(ctx).FromDisk("uploads", "lesson.mov").
	Encode(func(o *ffmpeg.Output) *ffmpeg.Output {
		return o.Video("libx264").
			CRF(23).
			Preset("medium").
			Audio("aac").
			AudioBitrate("128k").
			Width(1280)
	}).
	ToDisk("videos", "lesson.mp4")
if err != nil {
	return err
}

result, err := export.Run(ctx)
# 	_ = result
# 	return err
# }
```

:::

PHP uses the first input's disk by default. Uploads, local file objects and URLs use `filesystems.default`. The `toDisk` method selects another disk. The `visibility` method changes access for the published file, such as `public`.

Rust's `from_default` captures the configured disk name. The `to` method reuses that disk and `to_disk` selects another one. Configure private access on the destination disk. Building a plan validates the paths and settings. The `run` method opens the input and publishes the encode. The `queue` method dispatches the same plan to a worker.

Go's `FromDefault` and `FromDisk` methods take the output settings in the function you pass to `Encode`. The `To` method reuses the input's disk and `ToDisk` selects another one. Both validate the paths and settings and return a `*ffmpeg.DiskExport`, whose `Run` method publishes the encode and whose `Queue` method dispatches it to a worker.

### Choosing a Container

The destination extension selects the container. To produce WebM, you may encode the picture with VP9 and the audio with Opus. The remaining examples use an opened source named `media`. The native `save` method of Rust and the `Save` method of Go write to a local path.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('libvpx-vp9', crf: 31)
    ->audio('libopus', bitrate: '128k')
    ->videoOptions(['-row-mt', '1'])
    ->save('lesson.webm');
```

```rust [Laravel Rust]
media.export()
    .video("libvpx-vp9")
    .crf(31.0)
    .audio("libopus")
    .audio_bitrate("128k")
    .video_option("row-mt", 1)
    .save("lesson.webm")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("libvpx-vp9").
	CRF(31).
	Audio("libopus").
	AudioBitrate("128k").
	VideoOption("row-mt", 1).
	Save("lesson.webm")
# 	_ = result
# 	return err
# }
```

:::

An audio-only destination such as MP3, M4A or WAV selects the first audio stream. To write an MP3, choose the audio encoder and bitrate.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->audio('libmp3lame', bitrate: '192k')
    ->save('lesson.mp3');
```

```rust [Laravel Rust]
media.export()
    .audio("libmp3lame")
    .audio_bitrate("192k")
    .save("lesson.mp3")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Audio("libmp3lame").
	AudioBitrate("192k").
	Save("lesson.mp3")
# 	_ = result
# 	return err
# }
```

:::

## Copying Streams {#copying-streams}

To change the container without re-encoding, use the `copy` codec for each stream. The destination must support those codecs. Filters and accurate clips require decoding.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('copy')
    ->audio('copy')
    ->save('lesson.mkv');
```

```rust [Laravel Rust]
media.export()
    .video("copy")
    .audio("copy")
    .save("lesson.mkv")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("copy").
	Audio("copy").
	Save("lesson.mkv")
# 	_ = result
# 	return err
# }
```

:::

You may also copy an unencrypted HLS variant into one MP4 for download.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

FFMpeg::disk('streams')
    ->open('lessons/42/720p/index.m3u8')
    ->export()
    ->video('copy')
    ->audio('copy')
    ->save('downloads/lesson-42.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let variant = Ffmpeg::default().open("streams/lessons/42/720p/index.m3u8");
variant.export()
    .video("copy")
    .audio("copy")
    .save("streams/downloads/lesson-42.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _() error {
variant := ffmpeg.NewEngine().Open("streams/lessons/42/720p/index.m3u8")

result, err := variant.Export().
	Video("copy").
	Audio("copy").
	Save("streams/downloads/lesson-42.mp4")
# 	_ = result
# 	return err
# }
```

:::

Rust and Go open a trusted local playlist alongside its segments and initialization files. Their named-disk inputs accept standalone files.

## Configuring Video Quality {#configuring-video-quality}

Choose a constant quality with `crf` or a target bitrate. A positive integer such as `2500000` means bits per second. A string such as `2500k` carries a unit. PHP rejects floats and strings without units. Rust and Go also accept a positive integer string without a unit.

The encoder preset controls how much work the encoder spends on compression. A faster x264 preset such as `veryfast` usually produces a larger file at the same quality.

### Pixel Formats {#pixel-formats}

The default `libx264` pixel format is 8-bit 4:2:0, or `yuv420p`, including for HLS variants and two-pass outputs. This gives browsers and Apple devices a widely supported format even for 10-bit HEVC or 4:2:2 ProRes sources. Other encoders use their own pixel-format negotiation.

To encode 10-bit H.264 for a player that supports the High 10 profile, you may choose `yuv420p10le` as the pixel format. An explicit pixel format replaces the `yuv420p` default.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('libx264')
    ->pixelFormat('yuv420p10le')
    ->save('lesson-10-bit.mp4');
```

```rust [Laravel Rust]
media.export()
    .video("libx264")
    .pixel_format("yuv420p10le")
    .save("lesson-10-bit.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("libx264").
	PixelFormat("yuv420p10le").
	Save("lesson-10-bit.mp4")
# 	_ = result
# 	return err
# }
```

:::

### HDR and SDR Video {#hdr-and-sdr-video}

An HDR source carries PQ (`smpte2084`) or HLG (`arib-std-b67`) color tags. Changing the pixel format alone preserves the tags and HDR10 mastering-display and content-light metadata. The `color` method changes the tags. A transfer other than PQ or HLG also removes the HDR10 metadata.

Converting the picture to SDR requires a tonemapping filter. This example checks for `zscale` and `tonemap`, converts the pixels and marks the result as limited-range BT.709.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $media is the opened source.
$capabilities = FFMpeg::capabilities();

if ($capabilities->has('filters', 'zscale') && $capabilities->has('filters', 'tonemap')) {
    $media->export()
        ->videoFilter('zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,'
            .'tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p')
        ->color('bt709', 'bt709', 'bt709')
        ->video('libx264')
        ->save('lesson-sdr.mp4');
}
```

```rust [Laravel Rust]
let capabilities = media.engine.capabilities()?;

if capabilities.has("filters", "zscale") && capabilities.has("filters", "tonemap") {
    media.export()
        .video_filter(concat!(
            "zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,",
            "tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p",
        ))
        .color("bt709", "bt709", "bt709", "tv")
        .video("libx264")
        .save("lesson-sdr.mp4")?;
}
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media, engine *ffmpeg.Engine) error {
capabilities, err := engine.Capabilities()
if err != nil {
	return err
}

if capabilities.Has("filters", "zscale") && capabilities.Has("filters", "tonemap") {
	_, err = media.Export().
		VideoFilter("zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,"+
			"tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p").
		Color("bt709", "bt709", "bt709", "tv").
		Video("libx264").
		Save("lesson-sdr.mp4")
}
# 	return err
# }
```

:::

Rust and Go take the signal range as the fourth argument to `color` and `Color`. The value `tv` matches the final filter. An FFmpeg build with `libplacebo` also supports tonemapping.

## Two-Pass Encoding and Clipping {#two-pass-encoding-and-clipping}

Two-pass encoding targets a video bitrate. Each output gets private statistics that the second pass uses to allocate its bits.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('libx264', bitrate: '2500k')
    ->audio('aac')
    ->twoPass()
    ->save('two-pass.mp4');
```

```rust [Laravel Rust]
media.export()
    .video("libx264")
    .video_bitrate("2500k")
    .audio("aac")
    .two_pass()
    .save("two-pass.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("libx264").
	VideoBitrate("2500k").
	Audio("aac").
	TwoPass().
	Save("two-pass.mp4")
# 	_ = result
# 	return err
# }
```

:::

### Choosing a Clip Boundary

Accurate seeking is the default. To cut eight seconds starting at 12.5 seconds, encode the affected streams.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('libx264')
    ->audio('aac')
    ->clip('00:00:12.500', duration: 8)
    ->save('accurate.mp4');
```

```rust [Laravel Rust]
media.export()
    .video("libx264")
    .audio("aac")
    .clip(laravel_ffmpeg::export::timecode("00:00:12.500")?, Some(8.0))
    .save("accurate.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
start, err := ffmpeg.Timecode("00:00:12.500")
if err != nil {
	return err
}

result, err := media.Export().
	Video("libx264").
	Audio("aac").
	Clip(start, new(8.0)).
	Save("accurate.mp4")
# 	_ = result
# 	return err
# }
```

:::

Keyframe seeking allows stream copying. The clip may start at an earlier keyframe.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$media->export()
    ->video('copy')
    ->audio('copy')
    ->clip(12.5, end: 20.5, seek: 'keyframe')
    ->save('keyframe.mkv');
```

```rust [Laravel Rust]
media.export()
    .video("copy")
    .audio("copy")
    .clip_with_seek(12.5, Some(8.0), laravel_ffmpeg::export::Seek::Keyframe)
    .save("keyframe.mkv")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Video("copy").
	Audio("copy").
	ClipWithSeek(12.5, new(8.0), ffmpeg.SeekKeyframe).
	Save("keyframe.mkv")
# 	_ = result
# 	return err
# }
```

:::

Omit the duration and end to keep the remainder of the source. For example, PHP's `clip(30)`, Rust's `clip(30.0, None)`, and Go's `Clip(30, nil)` drop the first 30 seconds. Rust also accepts an absolute end for an accurate cut through `clip_to`, and Go through `ClipTo`. Timeline changes omit chapters unless you map them explicitly.

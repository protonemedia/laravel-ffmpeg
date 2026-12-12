# Joining Clips

You may join compatible clips without re-encoding their video. For recordings with different formats, you may encode each input to a common frame size, frame rate and audio layout.

## Joining Different Formats {#joining-different-formats}

These examples fit clips from two disks to a 720p canvas and produce stereo audio at 48 kHz. Rust's `ffmpeg` is an injected `MediaService`. In Go, `ffmpeg.From(ctx)` returns the service. Each stages the source and publishes the result to the chosen disk.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$first = FFMpeg::disk('clips')
    ->open('first.mp4');

$second = FFMpeg::disk('archive')
    ->open('second.mp4');

$first->concatTranscoded($second)
    ->conformVideo(1280, 720, frameRate: 30, fit: 'contain') // Or 'cover' or 'stretch'.
    ->conformAudio(sampleRate: 48000, channels: 2)
    ->video('libx264')
    ->audio('aac')
    ->toDisk('videos')
    ->save('joined.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::{laravel::DiskPath, transforms::Fit};

let first = DiskPath::new("clips", "first.mp4")?;
let second = ffmpeg.open_disk("archive", "second.mp4").await?;
let output = DiskPath::new("videos", "joined.mp4")?;
ffmpeg.execute(&first, &output, move |clip, target| {
    clip.concat_transcoded(&[second.media])
        .conform_video(1280, 720, 30, Fit::Contain)
        .conform_audio(48000, 2, None)
        .video_codec("libx264")
        .audio_codec("aac")
        .save(target)
}).await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Join(ctx context.Context) error {
	service := ffmpeg.From(ctx)

	first, err := ffmpeg.NewDiskPath("clips", "first.mp4")
	if err != nil {
		return err
	}
	second, err := service.OpenDisk(ctx, "archive", "second.mp4")
	if err != nil {
		return err
	}
	defer second.Close()
	output, err := ffmpeg.NewDiskPath("videos", "joined.mp4")
	if err != nil {
		return err
	}

	_, err = service.Execute(ctx, first, output, func(clip *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
		return clip.ConcatTranscoded(second.Media).
			ConformVideo(1280, 720, "30", ffmpeg.FitContain).
			ConformAudio(48000, 2, nil).
			VideoCodec("libx264").
			AudioCodec("aac").
			Save(target)
	})

	return err
}
```

:::

Transcoded concatenation uses each source's first video and audio tracks. Set a video size and frame rate and choose contain, cover or stretch. Select either audio conformance or video-only output. PHP exposes `conformVideo`, `conformAudio` and `withoutAudio`. Rust exposes `conform_video`, `conform_audio` and `without_audio`. Go exposes `ConformVideo`, `ConformAudio` and `WithoutAudio`.

The container and video timestamps must start at zero. Every source needs an audio track when conforming audio. Transcoded concatenation requires encoding for every selected stream.

## Joining Compatible Clips {#joining-compatible-clips}

Clips with matching codec parameters may use the concat demuxer. This example copies video and encodes AAC audio to avoid overlapping AAC timestamps at the join.

::: code-group

```php [Laravel PHP]
// $first and $second are the two opened clips.
$first->concat($second)
    ->export()
    ->video('copy')
    ->audio('aac')
    ->save('joined.mkv');
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let first = DiskPath::new("clips", "first.mp4")?;
let second = ffmpeg.open_disk("archive", "second.mp4").await?;
let output = DiskPath::new("clips", "joined.mkv")?;
ffmpeg.execute(&first, &output, move |clip, target| {
    clip.concat(&[second.media])?
        .export()
        .video("copy")
        .audio("aac")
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
service := ffmpeg.From(ctx)

first, err := ffmpeg.NewDiskPath("clips", "first.mp4")
if err != nil {
	return err
}
second, err := service.OpenDisk(ctx, "archive", "second.mp4")
if err != nil {
	return err
}
defer second.Close()
output, err := ffmpeg.NewDiskPath("clips", "joined.mkv")
if err != nil {
	return err
}

_, err = service.Execute(ctx, first, output, func(clip *ffmpeg.Media, target string) (*ffmpeg.ExportResult, error) {
	joined, err := clip.Concat(second.Media)
	if err != nil {
		return nil, err
	}

	return joined.Export().
		Video("copy").
		Audio("aac").
		Save(target)
})
# 	return err
# }
```

:::

The concat demuxer rejects incompatible inputs. It does not fall back to transcoding. Download URL inputs first with PHP's `download: true` Rust's `download_url`, or Go's `DownloadURL`. Neither joining method keeps chapters.

PHP publishes to the first input's disk unless you select another with `toDisk`. Rust accepts additional inputs as a slice, and Go as variadic arguments, with a disk key for each published output. Local Rust and Go builders take an explicit filesystem path. To defer the work, you may use `TransformRecipe::Concat` or `TransformRecipe::ConcatTranscoded` in a Rust queue plan, or `ffmpeg.NewConcatTransform` or `ffmpeg.NewConcatTranscodedTransform` in Go.

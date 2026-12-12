# Mixing Audio and Adding Background Music

You may add music under a recording or mix two tracks at levels you choose. Both operations combine the first audio stream of each input into stereo at 48 kHz.

## Adding Background Music {#adding-background-music}

Background music repeats at 20 percent volume by default. This example starts it 2.5 seconds into an uploaded video. In Rust, `upload` is an HTTP `UploadedFile` reference and `ffmpeg` is an injected `MediaService`. In Go, `upload` is the `*web.Upload` of a validated form.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $request is the current Laravel HTTP request.
$video = FFMpeg::open($request->file('video'));

$music = FFMpeg::disk('music')
    ->open('background.mp3');

// Start the music at 2.5 seconds, then repeat it at 20% volume until the video ends.
$video->backgroundMusic($music)
    ->at(2.5)
    ->video('copy')
    ->audio('aac', bitrate: '192k')
    ->save('with-music.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::export::Track;

let engine = ffmpeg.engine().clone();
let upload = upload.clone();
let music = ffmpeg.open_disk("music", "background.mp3").await?;

laravel::task::spawn_blocking(move || {
    let video = engine.open_upload(&upload)?;
    video.background_music(&music)
        .at(2.5)
        .video_codec("copy")
        .audio_settings(Track::default().codec("aac").bitrate("192k"))
        .save("with-music.mp4")
}).await??;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	"go.laravel.com/web"
)

func AddMusic(ctx context.Context, upload *web.Upload) error {
	service := ffmpeg.From(ctx)

	video, err := service.Engine().OpenUpload(upload)
	if err != nil {
		return err
	}

	music, err := service.OpenDisk(ctx, "music", "background.mp3")
	if err != nil {
		return err
	}
	defer music.Close()

	_, err = video.BackgroundMusic(music.Media).
		At(2.5).
		VideoCodec("copy").
		AudioSettings(ffmpeg.NewTrack().Codec("aac").Bitrate("192k")).
		Save("with-music.mp4")

	return err
}
```

:::

For a one-shot music bed, you may turn off repetition. Silence fills the rest of the video after the music ends. The following local Rust examples use the opened `video` and staged `music` on a blocking worker. The Go examples use them as `*ffmpeg.Media` values.

::: code-group

```php [Laravel PHP]
// $video and $music are the opened upload and music track.
$video->backgroundMusic($music, volume: 0.2, loop: false)
    ->video('copy')
    ->audio('aac')
    ->save('one-shot.mp4');
```

```rust [Laravel Rust]
# let (video, music) = (media.clone(), media);
video.background_music(&music)
    .added_volume(0.2)
    .repeat(false)
    .video_codec("copy")
    .audio_codec("aac")
    .save("one-shot.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(video, music *ffmpeg.Media) error {
result, err := video.BackgroundMusic(music).
	AddedVolume(0.2).
	Repeat(false).
	VideoCodec("copy").
	AudioCodec("aac").
	Save("one-shot.mp4")
# 	_ = result
# 	return err
# }
```

:::

## Mixing Tracks {#mixing-tracks}

A general mix plays the added track once by default. You may set both input gains and apply fades to their combined signal.

::: code-group

```php [Laravel PHP]
// $video and $music are the opened upload and music track.
// Set both gains, divide the mixed signal by two, then fade the final audio.
$video->mixAudio($music, volume: 0.4, originalVolume: 0.8, normalize: true)
    ->fadeIn(1, video: false)
    ->fadeOut(2, start: 18, video: false)
    ->video('copy')
    ->audio('aac')
    ->save('mixed.mp4');
```

```rust [Laravel Rust]
# let (video, music) = (media.clone(), media);
video.mix_audio(&music)
    .added_volume(0.4)
    .original_volume(0.8)
    .normalize(true)
    .audio_filter("afade=t=in:st=0:d=1")
    .audio_filter("afade=t=out:st=18:d=2")
    .video_codec("copy")
    .audio_codec("aac")
    .save("mixed.mp4")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(video, music *ffmpeg.Media) error {
result, err := video.MixAudio(music).
	AddedVolume(0.4).
	OriginalVolume(0.8).
	Normalize(true).
	AudioFilter("afade=t=in:st=0:d=1").
	AudioFilter("afade=t=out:st=18:d=2").
	VideoCodec("copy").
	AudioCodec("aac").
	Save("mixed.mp4")
# 	_ = result
# 	return err
# }
```

:::

The added track's initial gain is the `volume` argument in PHP the `added_volume` setter in Rust, and the `AddedVolume` method in Go. The `volume` method and the audio filter and fade methods process the mixed signal. Rust and Go accept audio fades as FFmpeg expressions. PHP's `loop` method, Rust's `repeat` method, and Go's `Repeat` method enable repetition.

A mix owns its graph, maps and single output. It requires audio encoding. Video may use stream copy until you add a video filter. Custom maps, graphs, watermarks, clips and two-pass encoding are unavailable.

To queue an uploaded recording, first save it on a named disk. Rust's `TransformRecipe::background_music` and `TransformRecipe::mix_audio` take a second `DiskPath` for the added track. Go's `ffmpeg.NewBackgroundMusicTransform` and `ffmpeg.NewAudioMixTransform` do the same.

## Timing and Duration {#timing-and-duration}

The primary source determines the output duration. A longer added track is trimmed. A shorter one ends in silence unless it repeats. A video without audio receives only the added track, and the primary source may also be audio-only.

The `at` method replaces any previous delay and rounds it to the nearest 48 kHz sample. It delays the added track from its first decoded sample. Repeats start with the first sample, so the initial delay occurs once. A delay beyond the primary duration contributes no sound.

Both sources need a finite positive duration, and the added source needs an audio stream. A primary source with video needs zero container and video origins. Its audio must have a known nonnegative origin. For repeating URL audio, download it first with PHP's `FFMpeg::openUrl` and `download: true`, Rust's `download_url`, or Go's `DownloadURL`.

## Mixing Levels {#mixing-levels}

Gains are nonnegative amplitude multipliers. A general mix starts with a gain of 1 on each track. The default mix adds both signals, which may clip. Enabling normalization halves each contribution while original audio is present.

> [!NOTE]
> Mix normalization controls levels as the tracks are added. To target a measured loudness for the finished track, see [Two-Pass Loudness Normalization](/transforming-media/two-pass-loudness-normalization).

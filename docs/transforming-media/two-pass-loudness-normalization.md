# Two-Pass Loudness Normalization

You may normalize one audio track to an integrated loudness target and a true-peak ceiling. Both passes read the same private lossless decode, including any clipping and channel processing you selected.

## Normalizing a Track {#normalizing-a-track}

This example normalizes four seconds of the second audio track to -18 LUFS. In Rust, `ffmpeg` is an injected `MediaService` and `source` is a reference to the input's `DiskPath`. In Go, `source` is the input's `ffmpeg.DiskPath`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$result = $media
    ->normalizeLoudness(
        integrated: -18,
        truePeak: -2,
        range: 7,
        linear: true,
        sampleRate: 48000,
        audio: 1,
    )
    ->clip(3, duration: 4)
    ->audioFilter('pan=mono|c0=c0,volume=0.5')
    ->audio('pcm_s24le')
    ->toDisk('audio')
    ->save('normalized.wav');

$result->measurement; // Non-finite statistics, such as for silence, are null.
$result->normalization;
$result->requestedMode;
$result->actualMode(); // FFmpeg can fall back to dynamic normalization.
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let output = DiskPath::new("audio", "normalized.wav")?;
let result = ffmpeg.normalize_loudness(source, &output, |loudness| {
    loudness.targets(-18.0, -2.0, 7.0)
        .linear(true)
        .sample_rate(48000)
        .audio_track(1)
        .clip(3.0, Some(4.0))
        .audio_filter("pan=mono|c0=c0,volume=0.5")
        .audio_codec("pcm_s24le")
}).await?;
let measured = &result.measurement;
let normalized = &result.normalization;
let requested = result.requested_mode;
let actual = result.actual_mode();
let receipt = &result.export;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Normalize(ctx context.Context, source ffmpeg.DiskPath) error {
	output, err := ffmpeg.NewDiskPath("audio", "normalized.wav")
	if err != nil {
		return err
	}

	result, err := ffmpeg.From(ctx).NormalizeLoudness(ctx, source, output, func(loudness *ffmpeg.Loudness) *ffmpeg.Loudness {
		return loudness.Targets(-18, -2, 7).
			Linear(true).
			SampleRate(48000).
			AudioTrack(1).
			Clip(3, new(4.0)).
			AudioFilter("pan=mono|c0=c0,volume=0.5").
			AudioCodec("pcm_s24le")
	})
	if err != nil {
		return err
	}

	measured := result.Measurement
	normalized := result.Normalization
	requested := result.RequestedMode
	actual := result.ActualMode()
	receipt := result.Export
# 	_, _, _, _, _ = measured, normalized, requested, actual, receipt

	return nil
}
```

:::

The default targets are -23 LUFS integrated, -2 dBTP true peak and a 7 LU loudness range. Both builders request linear normalization on the first audio track at 48 kHz and default to AAC encoding. The example selects PCM for the WAV output.

The result includes the original measurement, the final normalization statistics, the requested mode and the mode FFmpeg actually used. FFmpeg may fall back from linear to dynamic normalization. Non-finite statistics, including some measurements of silence, are `null` in PHP, `None` in Rust, and `nil` in Go.

Normalization creates one audio-only output. Apply channel processing in the audio filter chain. The builder rejects stream copy, video settings, custom graphs and additional inputs or outputs.

## Publishing the Result {#publishing-the-result}

PHP selects the destination with `toDisk`. Rust's `normalize_loudness` and Go's `NormalizeLoudness` service methods stage the input, run both passes and return the measurements with the disk receipt. For a deferred Rust export, you may queue `TransformRecipe::Loudness` and retrieve its durable file receipt. In Go, queue `ffmpeg.NewLoudnessTransform`. The raw `pan` filter shown above runs in the service's configuration closure.

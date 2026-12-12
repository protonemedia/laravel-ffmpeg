# Waveform Peaks Data

Waveform peaks describe the minimum and maximum signed sample values in each bucket of an audio track. You may use them to draw your own waveform. For a ready-to-display PNG, see [Rendering a Waveform](/transforming-media/frames-timelapse-and-storyboards#rendering-a-waveform).

## Reading Peaks {#reading-peaks}

The following example reads up to 1,000 buckets from the second audio track of an opened recording. Audio track numbers start at zero and count audio streams only. The local Rust example runs on a blocking worker. In Go, `media` is an opened `*ffmpeg.Media`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$peaks = $media->waveformPeaks(samplesPerBucket: 256)
    ->audioTrack(1) // Zero-based audio track, not a stream index.
    ->clip(10, duration: 30)
    ->mono() // Mix channels with equal weights.
    ->buckets(1000) // At most 1,000 buckets.
    ->get();

$peaks->sampleRate;
$peaks->duration();
$peaks->channels; // Channel-major signed 16-bit [min, max] pairs.
$peaks->bucketFrames;
$peaks->toArray();
```

```rust [Laravel Rust]
let peaks = media.waveform_peaks(256)
    .audio_track(1)
    .clip(10.0, Some(30.0))
    .mono(true)
    .buckets(1000)
    .get()?;

let sample_rate = peaks.sample_rate;
let duration = peaks.duration;
let extrema = &peaks.channels;
let frames_per_bucket = &peaks.bucket_frames;
let json = serde_json::to_value(&peaks)?;
```

```go [Laravel Go]
package lessons

import (
	"encoding/json/v2"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Peaks(media *ffmpeg.Media) ([]byte, error) {
	peaks, err := media.WaveformPeaks(256).
		AudioTrack(1).
		Clip(10, new(30.0)).
		Mono(true).
		Buckets(1000).
		Get()
	if err != nil {
		return nil, err
	}

	sampleRate := peaks.SampleRate
	duration := peaks.Duration
	extrema := peaks.Channels
	framesPerBucket := peaks.BucketFrames
# 	_, _, _, _ = sampleRate, duration, extrema, framesPerBucket

	return json.Marshal(peaks)
}
```

:::

By default, the first audio track retains separate channels. PHP defaults to 256 samples per bucket. Rust and Go take the bucket size as an argument. Mono mode mixes the channels with equal weights. The result includes the sample rate, duration in seconds, number of frames in each bucket and signed 16-bit minimum and maximum pairs grouped by channel. PHP exposes `toArray`. Rust exposes `Vec<Vec<[i16; 2]>>` for the channels and implements Serde serialization. Go exposes `[][][2]int16` in the `Channels` field and encodes the same JSON.

## Saving Peaks {#saving-peaks}

You may publish the version 1 JSON and read the same measurements in memory from one decode. In Rust, `source` is a reference to the recording's disk key and `ffmpeg` is an injected `MediaService`. In Go, `source` is the recording's `ffmpeg.DiskPath`.

::: code-group

```php [Laravel PHP]
// $media is an opened video on a Laravel disk.
$result = $media->waveformPeaks()
    ->buckets(2000)
    ->toDisk('waveforms')
    ->save('lesson.json');

$result->peaks;
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::DiskPath;

let output = DiskPath::new("waveforms", "lesson.json")?;
let result = ffmpeg.waveform_peaks(source, &output, 256, |peaks| {
    peaks.buckets(2000)
}).await?;
let peaks = result.peaks;
let receipt = result.export;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context, source ffmpeg.DiskPath) error {
output, err := ffmpeg.NewDiskPath("waveforms", "lesson.json")
if err != nil {
	return err
}

result, err := ffmpeg.From(ctx).WaveformPeaks(ctx, source, output, 256, func(peaks *ffmpeg.Peaks) *ffmpeg.Peaks {
	return peaks.Buckets(2000)
})
if err != nil {
	return err
}

peaks := result.Peaks
receipt := result.Export
# 	_, _ = peaks, receipt
# 	return nil
# }
```

:::

The Rust and Go services return the extrema with the file receipt. The queued `WaveformPeaks` operation, `ffmpeg.WaveformPeaksOperation` in Go, accepts a samples-per-bucket value and publishes the JSON for later reading.

> [!NOTE]
> The limit is 100,000 channel-buckets across all channels. The package removes its private PCM file after processing.

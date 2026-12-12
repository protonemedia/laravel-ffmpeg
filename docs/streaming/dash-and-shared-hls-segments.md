# DASH and Shared HLS Segments

A DASH player switches between representations in an adaptation set. To serve both DASH and HLS, you may publish HLS playlists that reference the same fragmented MP4 segments.

## Defining Representations

Give each representation a name, an adaptation set and a single stream map. The example creates two video resolutions and one audio representation for a lesson.

::: code-group

```php [Laravel PHP]
// $media is the opened lesson video.
$result = $media->dash(segmentDuration: 2)
    ->adaptationSet('picture', 'video')
    ->adaptationSet('sound', 'audio')
    ->representation('low', 'picture', fn ($video) => $video
        ->map('0:v:0')
        ->resize(width: 640)
        ->video(bitrate: '800k'))
    ->representation('high', 'picture', fn ($video) => $video
        ->map('0:v:0')
        ->video(bitrate: '2500k'))
    ->representation('audio', 'sound', fn ($audio) => $audio
        ->map('0:a:0')
        ->audio(bitrate: '128k'))
    ->sharedHls()
    ->toDisk('videos')
    ->save('course/manifest.mpd');

$result->manifest();
$result->hlsPlaylist(); // Available only with sharedHls().
$result->playback();    // Protected HLS inventory; requires sharedHls().
$result->adaptationSets();

$result->representation('low')
    ->files();
```

```rust [Laravel Rust]
use laravel_ffmpeg::streaming::{DashRepresentation, Presentation};

let low = DashRepresentation::video("low", "picture", "0:v:0", 800_000)
    .width(640);
let high = DashRepresentation::video("high", "picture", "0:v:0", 2_500_000);
let audio = DashRepresentation::audio("audio", "sound", "0:a:0", 128_000);

let result = media.dash(2.0)
    .representation(low)
    .representation(high)
    .representation(audio)
    .shared_hls(true)
    .save("videos/course/manifest.mpd")?;

let manifest = &result.manifest;
let adaptation_sets = &result.adaptation_sets;
let low_files = result.representations.get("low");
if let Some(master) = &result.hls_playlist {
    let playback = Presentation::open(master)?.select_variants(&["low"])?;
    let inventory_json = playback.inventory()?;
}
```

```go [Laravel Go]
package lessons

import ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"

func PublishDASH(media *ffmpeg.Media) error {
	low := ffmpeg.VideoRepresentation("low", "picture", "0:v:0", 800_000).
		Width(640)
	high := ffmpeg.VideoRepresentation("high", "picture", "0:v:0", 2_500_000)
	audio := ffmpeg.AudioRepresentation("audio", "sound", "0:a:0", 128_000)

	result, err := media.DASH(2).
		Representation(low).
		Representation(high).
		Representation(audio).
		SharedHLS(true).
		Save("videos/course/manifest.mpd")
	if err != nil {
		return err
	}

	manifest := result.Manifest
	adaptationSets := result.AdaptationSets
	lowFiles := result.Representations["low"]
# 	_, _, _ = manifest, adaptationSets, lowFiles
	if result.HLSPlaylist != "" {
		presentation, err := ffmpeg.OpenPresentation(result.HLSPlaylist)
		if err != nil {
			return err
		}
		playback, err := presentation.SelectVariants("low")
		if err != nil {
			return err
		}
		inventoryJSON, err := playback.Inventory()
# 	_ = inventoryJSON
		if err != nil {
			return err
		}
	}

	return nil
}
```

:::

Declare each set in PHP, or use the same set name on related Rust or Go representations. Video defaults to H.264 and audio uses AAC. For VP9, select `libvpx-vp9` and give its representations their own set. Players switch within a set using the same decoder, so all members must use the same encoder.

The representations share one accurately timed clip. The exporter chooses the muxer and aligns keyframes across all representations. DASH supports finite, clear presentations. Live DASH, two-pass encoding, encryption, DRM and protected DASH descriptors are outside its scope.

## Publishing the Manifest

The exporter limits the size of the MPD, validates its XML and checks the files it references. Media files publish first, then any shared playlists and finally the entry manifest. Publication spans several files, so retain the result to identify the objects from this export.

In PHP, the result records the `dash-init`, `dash-segment` and `dash-manifest` roles. It supports queued exports, cancellation and events. A Rust `DashResult` contains the manifest, adaptation sets, files per representation and an optional HLS master. Its native builder supports shared HLS. The named-disk DASH plan supports queueing and publishes the MPD without a shared HLS master. Go's `*ffmpeg.DASHResult` holds the same fields, with an empty `HLSPlaylist` when no master was written, and `ffmpeg.DASHOperation` queues the named-disk plan.

## Serving the Shared HLS Playlist

The shared master names its video variants after their DASH representations. Selecting `low` keeps that video and the audio it references. PHP exposes the HLS inventory through `playback` and its queued completion event. For Rust and Go, open the optional HLS master with `Presentation::open` or `ffmpeg.OpenPresentation` and save its inventory.

Signed HLS routes cover the shared media, HLS playlists and HLS master. Your application serves the MPD separately. The HLS merger takes completed HLS presentations. A DASH result or an MPD cannot be passed to it directly. See [Serving Protected HLS](/streaming/serve-protected-hls-with-laravel).

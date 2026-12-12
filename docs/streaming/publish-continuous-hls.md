# Publishing Continuous HLS

A live HLS session publishes a playlist while FFmpeg is still running. A viewer may start playback as soon as the first segment appears. The playlist moves forward with each new segment, and the session retains one extra window of files for viewers still reading the previous playlist.

## Publishing a Camera

Use a trusted HTTP, HTTPS or RTSP URL without embedded credentials. This example publishes two-second segments and keeps the most recent six in the playlist. Both publishers accept segment durations from 0.1 to 3,600 seconds and windows of 2 to 1,000 segments. PHP defaults to six seconds and six segments. Rust and Go take both values explicitly. The publish callback runs after the playlist and its segments are readable.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $trustedCameraUrl comes from your own configuration, never from user input.
$session = FFMpeg::liveHls($trustedCameraUrl, segmentDuration: 2, window: 6)
    ->toDisk('videos')
    ->retry(maxRetries: 3, delay: 1)
    ->timeout(3600)
    ->cancelWhen(fn () => $this->shouldStop()) // Your own stop condition.
    ->onPublish(function ($snapshot) {
        // The playlist and its referenced segments are readable now.
    });

$result = $session->run('live/unique-session-id');
```

```rust [Laravel Rust]
use laravel_ffmpeg::{Ffmpeg, Result};
use std::path::Path;
use std::time::Duration;

fn publish_camera(
    engine: &Ffmpeg,
    trusted_camera_url: &str,
    session_directory: &Path,
    should_stop: impl Fn() -> bool + Send + Sync + 'static,
) -> Result<()> {
    let result = engine.live_source(trusted_camera_url)?
        .live_hls(2.0, 6)
        .retry(3, Duration::from_secs(1), false)
        .timeout(Duration::from_secs(3600))
        .cancel_when(should_stop)
        .on_publish(|snapshot| {
            println!("{} segments published", snapshot.published_segments);
            Ok(())
        })
        .run(session_directory)?;
    println!("{:?}: {}", result.status, result.playlist.display());
    Ok(())
}
```

```go [Laravel Go]
package cameras

import (
	"fmt"
	"time"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func PublishCamera(engine *ffmpeg.Engine, trustedCameraURL, sessionDirectory string, shouldStop func() bool) error {
	source, err := engine.LiveSource(trustedCameraURL)
	if err != nil {
		return err
	}

	result, err := source.LiveHLS(2, 6).
		Retry(3, time.Second, false).
		Timeout(time.Hour).
		CancelWhen(shouldStop).
		OnPublish(func(snapshot *ffmpeg.LiveResult) error {
			fmt.Println(snapshot.PublishedSegments, "segments published")
			return nil
		}).
		Run(sessionDirectory)
	if err != nil {
		return err
	}

	fmt.Printf("%s: %s\n", result.Status, result.Playlist)

	return nil
}
```

:::

The `run` method blocks until the source ends or the session stops. PHP writes to the selected Laravel disk. Rust and Go take a local directory visible to the serving process. Both publish one clear H.264/AAC rendition in MPEG-TS. For finite output with adaptive variants, fMP4 or encryption, see [Adaptive HLS and Encryption](/streaming/adaptive-hls-and-encryption). The live publisher does not implement low-latency HLS.

> [!WARNING]
> Give each session a fresh, empty destination and supervise a single writer. The storage must replace each file atomically. Start a new session after a worker restarts. Restrict reachable hosts because URL validation alone doesn't prevent server-side request forgery.

### Replaying a File

To serve an existing video in real time, start the same session from opened media. Choose a separate destination for the replay.

::: code-group

```php [Laravel PHP]
// $media is the opened lesson video.
$result = $media->liveHls(segmentDuration: 2, window: 6)
    ->toDisk('videos')
    ->run('live/another-session-id');
```

```rust [Laravel Rust]
use laravel_ffmpeg::{Media, Result};

fn replay_file(media: &Media) -> Result<()> {
    media.live_hls(2.0, 6).run("videos/live/another-session-id")?;
    Ok(())
}
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
_, err := media.LiveHLS(2, 6).Run("videos/live/another-session-id")
# 	return err
# }
```

:::

## Stopping and Reconnecting

A clean end of input writes `EXT-X-ENDLIST`. PHP returns the `completed` status, Rust returns `LiveStatus::Completed`, and Go returns `ffmpeg.LiveCompleted`. Cancellation and timeouts preserve the last playable playlist without an end marker. PHP returns `cancelled` or `timed_out`, Rust returns `LiveStatus::Cancelled` or `LiveStatus::TimedOut`, and Go returns `ffmpeg.LiveCancelled` or `ffmpeg.LiveTimedOut`. Both the session timeout and the process deadline limit how long the session runs.

Your stop callback may signal cancellation between updates. In PHP, you may also call the session's `stop` method. In Rust, take its `stop_handle` before calling `run`, then call `stop` on that handle from another thread. In Go, call the `Stop` method of the `*ffmpeg.LiveHLS` from another goroutine.

FFmpeg may report a clean end of stream after a camera disconnects. To retry this case, pass `reconnectOnEof: true` in PHP or `true` for the third argument of Rust's `retry` method or Go's `Retry` method. Retries are disabled by default. Both publishers accept up to 10,000 retries with a delay of up to 3,600 seconds. PHP's `retry` defaults to a one-second delay, and Rust and Go take an explicit duration. A successful reconnect continues the segment sequence and marks the discontinuity.

Source or storage failures end the run once applicable retries are exhausted. PHP throws a sanitized `MediaException` with a bounded inventory of published files. Rust and Go return an error. Retain the latest publish snapshot to identify files already advertised by the session.

For a single RTSP capture, use `openRtsp` in PHP `open_rtsp` in Rust, or `OpenRTSP` in Go. PHP's live acceptance tests cover local files, HTTP and a MediaMTX RTSP server. Rust verifies the live lifecycle with local media and tests the RTSP options with a camera stand-in.

# Progress, Results, and Failures

A completed export returns an inventory of its published files. A queued export also makes this inventory available to the application. See [Queueing Conversions](/running-exports/queue-conversions).

## Reporting Progress

A progress callback tells you which pass is running and how far the encoder has progressed. The percentage, speed and estimated time remaining are available only when FFmpeg supplies enough information.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Progress;

// $media is the opened source.
$export = $media->export()
    ->onProgress(function (Progress $progress) {
        if ($progress->isEncoding()) {
            $progress->percentage; // Nullable, like speed and remainingSeconds.
            $progress->pass; // Out of $progress->totalPasses.
        }
    });
```

```rust [Laravel Rust]
let export = media.export()
    .on_progress(|progress| {
        if progress.is_encoding() {
            println!("Pass {}/{}: {:?}%", progress.pass, progress.total_passes, progress.percentage);
        }
    });
```

```go [Laravel Go]
package lessons

import (
	"fmt"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func WithProgress(media *ffmpeg.Media) *ffmpeg.Output {
	return media.Export().
		OnProgress(func(progress ffmpeg.Progress) {
			if progress.IsEncoding() && progress.Percentage != nil {
				fmt.Printf("Pass %d/%d: %.0f%%\n", progress.Pass, progress.TotalPasses, *progress.Percentage)
			}
		})
}
```

:::

PHP stops and reaps the encoder when the callback throws `ExportCancelled`. Rust passes a borrowed `Progress` to the observer. To request cancellation from application code, use `cancel_when` with a shared flag. Go passes an `ffmpeg.Progress` value, whose optional measurements are pointers, and offers `CancelWhen`.

### Listening for Export Events {#listening-for-export-events}

A Laravel event listener lets you track exports across your application. Progress includes staging and publication as well as encoding, so an update may have no percentage.

::: code-group

```php [Laravel PHP]
use Illuminate\Support\Facades\Event;
use ProtoneMedia\LaravelFFMpeg\Events\ExportProgress;

Event::listen(ExportProgress::class, function (ExportProgress $event) {
    $operationId = $event->operationId;
    $outputs = $event->outputs; // Destination disk names (or null) and paths, never input URLs.
    $progress = $event->progress;
});
```

```rust [Laravel Rust]
use laravel::event::Event;
use laravel_ffmpeg::laravel::{ExportEvent, ExportState};

async fn log_progress(event: Event<ExportEvent>) {
    if let ExportState::Progress(progress) = &event.state {
        println!("{}: {:?}%", event.plan.output().path, progress.percentage);
    }
}

let app = laravel::Application::configure().with_events(|events, _| {
    events.listen(log_progress);
});
```

```go [Laravel Go]
# package bootstrap
#
# import (
# 	"context"
# 	"log/slog"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	laravel "go.laravel.com"
# )
#
func LogProgress(ctx context.Context, event ffmpeg.ExportEvent) error {
	if event.State == ffmpeg.ExportProgress && event.Progress.Percentage != nil {
		slog.InfoContext(ctx, "FFmpeg progress", "path", event.Plan.Output().Path, "percentage", *event.Progress.Percentage)
	}

	return nil
}

func Options() laravel.Options {
	return laravel.Options{
		Packages:  []laravel.Package{ffmpeg.New()},
		Listeners: []laravel.Listener{laravel.Listen(LogProgress)},
	}
}
```

:::

PHP dispatches `ExportStarting`, `ExportProgress`, `ExportFailed`, `ExportCancelled` and `ExportCompleted`. Completion follows publication and cleanup. An operation has its own ID, including an HLS or queued operation. Use `QueuedExportCompleted` to observe the entire queued workflow.

A PHP worker checks cancellation before progress listeners run. Synchronous listeners may stop the operation by throwing `ExportCancelled`. Exceptions from those listeners and progress callbacks propagate to the caller. An asynchronous listener runs too late to cancel the operation.

Laravel Rust's `MediaService::export` and its regular queue job emit `ExportEvent`. Its `ExportState` describes the change and its `attempt` identifies queued work. The service may combine progress updates and reports listener errors to Laravel. Use the native encoder's cancellation predicate to stop a native export. In Laravel Go, the `Export` and `Queue` methods of the `MediaService` and the `ExportJob` dispatch `ffmpeg.ExportEvent`, whose `State` describes the change and whose `Attempt` identifies queued work. Register a listener with `laravel.Listen`.

> [!NOTE]
> Setting `FFMPEG_ENABLE_EVENTS` to `false` disables package events. Keep events enabled for PHP listeners that store completion inventories. Callbacks, cancellation, publication and queue chains still run. Rust and Go retain the job receipt on their results disk independently of events.

## Inspecting a Result

You may look up a generated file or inspect the commands that ran. A PHP result exposes its files and redacted process summaries. In Rust, wrap the operation in `Ffmpeg::record` to retain process summaries, including after a failure. In Go, wrap it in the `Record` method of an `*ffmpeg.Engine`.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;

// $export is the configured lesson export.
try {
    $result = $export->video('libx264')
        ->audio('aac')
        ->save('lesson.mp4');

    $file = $result->file();
    $file->path;

    $result->file('lesson.mp4', disk: 'uploads');
    $result->files();
    $result->processes();

    $stream = $file->readStream();
    try {
        // Read from the stream here.
    } finally {
        fclose($stream);
    }
} catch (MediaException $exception) {
    // phase, category, diagnostics, published, and destination describe the failure.
}
```

```rust [Laravel Rust]
let (outcome, processes) = ffmpeg.engine().record(|engine| {
    engine.open("lesson.mov")
        .export()
        .video("libx264")
        .audio("aac")
        .save("lesson.mp4")
});
for process in processes {
    println!("Exit {:?} after {:?}", process.exit_code, process.elapsed);
}
let result = outcome?;
if let Some(path) = result.file() {
    let stream = std::fs::File::open(path)?;
    // Read the local file here. Dropping the handle closes it.
}
```

```go [Laravel Go]
# import (
# 	"context"
# 	"fmt"
# 	"os"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
var result *ffmpeg.ExportResult
processes, err := ffmpeg.From(ctx).Engine().Record(func(engine *ffmpeg.Engine) error {
	var err error
	result, err = engine.Open("lesson.mov").
		Export().
		Video("libx264").
		Audio("aac").
		Save("lesson.mp4")

	return err
})
for _, process := range processes {
	fmt.Println("Exit", process.ExitCode, "after", process.Elapsed)
}
if err != nil {
	return err
}

if path, ok := result.File(); ok {
	stream, err := os.Open(path)
	if err != nil {
		return err
	}
	defer stream.Close()
	// Read the local file here.
}
# 	return nil
# }
```

:::

A PHP `MediaException` reports the phase, category, diagnostics, destination and already published files for encoding, validation or publication failures. Rust returns a `Result`. A local `ExportResult` contains filesystem paths. A `DiskExportResult` contains disk paths with asynchronous `read_stream` and `size` methods. Go returns an `error`, and its `ffmpeg.DiskPath` values have `ReadStream`, `Size`, `URL` and `TemporaryURL` methods.

### Inspecting an Audio Analysis

To read FFmpeg's volume measurements, analyze the first audio track and inspect the process's error output.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$analysis = $media->analyze('volumedetect', audio: 0);

$analysis->successful();
$analysis->errorOutput();
$analysis->throw();
```

```rust [Laravel Rust]
let analysis = media.volume_detect(0)?;
println!("{}", analysis.stderr);
```

```go [Laravel Go]
# import (
# 	"fmt"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
analysis, err := media.VolumeDetect(0)
if err != nil {
	return err
}

fmt.Println(analysis.Stderr)
# 	return nil
# }
```

:::

PHP returns the analysis result for a nonzero exit. Call `throw` to turn it into an exception. Rust and Go return an error for a failed process and expose successful measurements in `ProcessOutput::stderr` and the `Stderr` field.

### Handling Partial Publication {#handling-partial-publication}

A publication may fail after some files have reached their destinations. The failure records those files. Published objects may have replaced earlier versions and remain until your application cleans them up. Normal completion, failure and cancellation release private workspaces and two-pass statistics.

## Deleting Generated Files {#deleting-generated-files}

After authorizing cleanup, you may inspect and delete the files owned by the root export result. A variant view represents only one part of a presentation.

::: code-group

```php [Laravel PHP]
// $result is the result returned by the save method.
foreach ($result->files() as $file) {
    if ($file->owned && ! $file->delete()) {
        throw new \RuntimeException('Cannot delete '.$file->path);
    }
}
```

```rust [Laravel Rust]
# let result: laravel_ffmpeg::laravel::DiskExportResult = todo!();
// Authorize cleanup and check that these object keys still belong to this export.
for file in result.artifacts.files().iter().filter(|file| file.owned) {
    println!("{}/{} ({} bytes)", file.path.disk, file.path.path, file.bytes);
}
result.delete().await?;
```

```go [Laravel Go]
# import (
# 	"context"
# 	"fmt"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context, result *ffmpeg.DiskExportResult) error {
// Authorize cleanup and check that these object keys still belong to this export.
for _, file := range result.Artifacts.Files() {
	if file.Owned {
		fmt.Printf("%s/%s (%d bytes)\n", file.Path.Disk, file.Path.Path, file.Bytes)
	}
}

return result.Delete(ctx)
# }
```

:::

A Rust or Go disk receipt records each artifact's destination, size, role and ownership. Older receipts retain their original path list and cleanup behavior. PHP's file-level `delete` method addresses one path and returns `false` for a borrowed file. Filesystem exceptions propagate.

> [!WARNING]
> Check application references before deleting or reusing a key. Other presentations may still use the same file. Deletion is not transactional, and players may retain cached copies. Keep the original HLS inventory to establish ownership. A merged master borrows shared files.

### Cleaning Up Older Playlists

Without a retained inventory, a playlist walker discovers the master, nested playlists, segments, initialization files and same-disk keys. It asks your application to approve every discovered path before deleting any file.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $exclusivePaths comes from application-owned records, never from the request.
$approvedPaths = array_fill_keys($exclusivePaths, true);

FFMpeg::disk('streams')
    ->playlist('lesson/master.m3u8')
    ->deleteAllFiles(fn (string $path): bool => isset($approvedPaths[$path]));
```

```rust [Laravel Rust]
use laravel_ffmpeg::streaming::HlsPlaylist;

let playlist = HlsPlaylist::new("storage/streams", "lesson/master.m3u8")?;
# let exclusive_paths = std::collections::HashSet::<String>::new();
// exclusive_paths contains application-approved object keys relative to storage/streams.
playlist.delete_all_files(|key| Ok(exclusive_paths.contains(key)))?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(exclusivePaths map[string]bool) error {
playlist, err := ffmpeg.NewHLSPlaylist("storage/streams", "lesson/master.m3u8")
if err != nil {
	return err
}

// exclusivePaths contains application-approved object keys relative to storage/streams.
return playlist.DeleteAllFiles(func(key string) (bool, error) {
	return exclusivePaths[key], nil
})
# }
```

:::

The raw walkers of Rust and Go take a local storage root. Named-disk protected playback uses its stored `DiskInventory`. An external or root-relative reference aborts discovery before deletion. Keys on another disk remain undiscovered. Prevent concurrent playlist changes, since an adapter failure during deletion may leave a partial result.

## Limiting Execution Time {#limit-an-operations-execution-time}

The operation timeout covers probing, encoding and publication. An idle timeout also bounds how long a child process may go without producing output.

::: code-group

```php [Laravel PHP]
// $media is the opened source.
$result = $media->export()
    ->timeout(900)
    ->idleTimeout(30)
    ->video('libx264', bitrate: '2500k')
    ->twoPass()
    ->save('lesson.mp4');
```

```rust [Laravel Rust]
use std::time::Duration;

let result = media.export()
    .timeout(Duration::from_secs(900))
    .idle_timeout(Duration::from_secs(30))
    .video("libx264")
    .video_bitrate("2500k")
    .two_pass()
    .save("lesson.mp4")?;
```

```go [Laravel Go]
# import (
# 	"time"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media) error {
result, err := media.Export().
	Timeout(15 * time.Minute).
	IdleTimeout(30 * time.Second).
	Video("libx264").
	VideoBitrate("2500k").
	TwoPass().
	Save("lesson.mp4")
# 	_ = result
# 	return err
# }
```

:::

PHP accepts seconds and clears a per-operation override with `null`. Rust and Go take a positive duration. The configured process `timeout` and `idle_timeout` still apply. The first limit reached stops and reaps the child process. Files already published remain in the failure inventory. A check between transfers or callbacks cannot interrupt a blocking storage driver call. Configure timeouts on the storage adapter as well.

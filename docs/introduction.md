# Introduction

Laravel FFmpeg lets you encode video, extract frames, process audio, and publish adaptive streams from Laravel PHP, Laravel Rust, or Laravel Go. You may run an export in the current request or send it to a queue worker.

**FFmpeg for Laravel Rust and Laravel Go is in beta.** Their public APIs may change before the first stable release.

The following example encodes a lesson on your application's default disk. It preserves the aspect ratio and writes H.264 video with AAC audio.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$result = FFMpeg::open('lessons/original.mp4')
    ->export()
    ->resize(width: 1280)
    ->video('libx264', crf: 23)
    ->audio('aac', bitrate: '128k')
    ->save('lessons/720p.mp4');
```

```rust [Laravel Rust]
use laravel_ffmpeg::Ffmpeg;

let result = Ffmpeg::from_default("lessons/original.mp4")?
    .width(1280)
    .video("libx264")
    .crf(23.0)
    .audio("aac")
    .audio_bitrate("128k")
    .to("lessons/720p.mp4")?
    .run().await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Encode(ctx context.Context) (*ffmpeg.DiskExportResult, error) {
	export, err := ffmpeg.From(ctx).FromDefault(ctx, "lessons/original.mp4").
		Encode(func(o *ffmpeg.Output) *ffmpeg.Output {
			return o.Width(1280).Video("libx264").CRF(23).Audio("aac").AudioBitrate("128k")
		}).
		To("lessons/720p.mp4")
	if err != nil {
		return nil, err
	}

	return export.Run(ctx)
}
```

:::

A completed export lists the files it published, including any playlists, segments, and keys. See [Queueing Conversions](/running-exports/queue-conversions) to dispatch the same work to a worker.

Choose **Laravel PHP**, **Laravel Rust**, or **Laravel Go** above an example. The guide remembers your choice across pages. PHP examples use the `FFMpeg` facade. In Rust, register `FfmpegServiceProvider` to use `Ffmpeg` with Laravel disks and queues. Examples that use an injected service receive it as `ffmpeg: Inject<MediaService>`. In Go, add `ffmpeg.New()` to your application's packages, then call `ffmpeg.From(ctx)` for the `MediaService` of a request or job. See [Installation](/installation#publishing-the-configuration).

In the Rust examples, `media` is an opened `Media`. Use a function that returns `Result` for examples that propagate errors with `?`. In the Go examples, `media` is an opened `*ffmpeg.Media`, and every operation that can fail returns an `error` as its last result. See [Laravel PHP, Rust, and Go](/php-rust-and-go) for storage, queue, and playback conventions.

> [!NOTE]
> Applications upgrading Laravel PHP from version 8 should follow the [upgrade guide](https://github.com/protonemedia/laravel-ffmpeg/blob/main/UPGRADE.md). Version 9 uses Laravel's Process, Storage, HTTP, and Queue facilities and replaces the PHP-FFMpeg format and filter objects. The [version 8 documentation](https://github.com/protonemedia/laravel-ffmpeg/tree/8.x) remains available.

## Support Laravel FFmpeg {#sponsor-us}

[<img src="https://inertiaui.com/visit-card.jpg" alt="Inertia UI: The parts every serious Inertia app needs, already built." />](https://inertiaui.com/?utm_source=github&utm_campaign=laravel-ffmpeg)

You may support Laravel FFmpeg through [Inertia UI](https://inertiaui.com/?utm_source=github&utm_campaign=laravel-ffmpeg), a set of Laravel-first components for Inertia.js apps with Vue 3 and React 19. Inertia Table and Inertia Forms are premium packages, and Inertia Modal and Inertia Notifications are free.

- [Inertia Table](https://inertiaui.com/inertia-table?utm_source=github&utm_campaign=laravel-ffmpeg) defines the query, sorting, filters, exports, saved views, and bulk actions of a table in one PHP class.
- [Inertia Forms](https://inertiaui.com/inertia-forms?utm_source=github&utm_campaign=laravel-ffmpeg) builds forms with over 30 field types, validation, uploads, model binding, and wizards from one PHP class.
- [Inertia Modal](https://inertiaui.com/inertia-modal/docs/introduction?utm_source=github&utm_campaign=laravel-ffmpeg) opens any route in a modal or slideover without changes to your routes or controllers.
- [Inertia Notifications](https://inertiaui.com/inertia-notifications?utm_source=github&utm_campaign=laravel-ffmpeg) adds toasts, a notification inbox, and preferences that users set themselves.

Sponsorship is also available through [GitHub Sponsors](https://github.com/sponsors/pascalbaljet).

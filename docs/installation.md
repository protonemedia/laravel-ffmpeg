# Installation

Install matching releases of FFmpeg and FFprobe, version 9.0 or later. Include the encoders, muxers, filters, and protocols your application uses. The package checks the binaries the first time it needs them, so loading your configuration starts no subprocesses.

| Requirement | Laravel PHP | Laravel Rust | Laravel Go |
| --- | --- | --- | --- |
| Language | PHP 8.4 or later in the 8.x series, with the DOM extension | Rust 1.99 or later | Go 1.27 or later |
| Framework | Laravel 13.44.1 or later in the 13.x series | Version 0.5.0 or later in the 0.5, 0.6, and 0.7 series of the [laravel-rust crate](https://crates.io/crates/laravel-rust) | Version 0.4.0 or later in the 0.4 through 0.7 series of [go.laravel.com](https://go.laravel.com) |
| Package manager | Composer | Cargo | Go modules |

Add Laravel FFmpeg to your application.

::: code-group

```bash [Laravel PHP]
composer require pbmedia/laravel-ffmpeg
```

```toml [Laravel Rust]
[dependencies]
laravel-ffmpeg = "0.3.0-beta.2"
```

```bash [Laravel Go]
go get github.com/protonemedia/laravel-go-ffmpeg@v0.1.0-beta.4
```

:::

**FFmpeg for Laravel Rust is in beta.** Cargo resolves the package and framework from crates.io. The [Laravel Rust application skeleton](https://github.com/laravel/rust) includes the framework dependency.

Composer discovers the PHP service provider and facade. Applications on Laravel 9 through 12 may install [version 8](https://github.com/protonemedia/laravel-ffmpeg/tree/8.x). Cargo enables the `laravel` feature by default, including the service provider, disks, queues, and signed playback routes. For synchronous processing outside Laravel, you may set `default-features = false` on the dependency.

**FFmpeg for Laravel Go is in beta.** The module works with go.laravel.com 0.4 through 0.7. CI tests 0.4.0 and the newest release. `go get` lists the module as `// indirect` in `go.mod` until your code imports it. Add the package to `bootstrap/app.go` before you run `go mod tidy`, because `go mod tidy` removes a module that no code imports. A Go program outside Laravel may use `ffmpeg.NewEngine()` for synchronous processing without the package.

## Publishing the Configuration {#publishing-the-configuration}

Publish the configuration file in a PHP application. In a Rust application, register the provider on your application builder and configure its `LaravelConfig` section. In a Go application, add the package to `Packages` in `bootstrap/app.go` and change its `LaravelConfig` in the function you pass to `ffmpeg.New`.

::: code-group

```bash [Laravel PHP]
php artisan vendor:publish --provider="ProtoneMedia\LaravelFFMpeg\Support\ServiceProvider" --tag=config
```

```rust [Laravel Rust]
use laravel::Application;
use laravel_ffmpeg::laravel::{FfmpegServiceProvider, LaravelConfig};

let app = Application::configure()
    .with_providers(|providers| { providers.add(FfmpegServiceProvider); })
    .with_config(|config, _| {
        let settings = config.section_mut::<LaravelConfig>();
        settings.engine.threads = Some(4);
        settings.results_disk = "private".into();
    });
```

```go [Laravel Go]
package bootstrap

import (
	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	laravel "go.laravel.com"
)

func Options() laravel.Options {
	return laravel.Options{
		Packages: []laravel.Package{
			ffmpeg.New(func(cfg *ffmpeg.LaravelConfig) {
				cfg.Engine.Threads = 4
				cfg.ResultsDisk = "private"
			}),
		},
	}
}
```

:::

Laravel PHP reads the published `config/laravel-ffmpeg.php` file. In Laravel Rust, `results_disk` names a private disk accessible to your workers. In Laravel Go, `ResultsDisk` does the same. The package reads the `FFMPEG_*` environment variables first, so the function only changes the settings you name. See [Configuration and Security](/deployment-and-development/configuration-and-security) for option restrictions and diagnostic settings.

### Watermark Images

Both packages use FFmpeg to position, resize, and blend a watermark. Laravel PHP also offers image edits through [Intervention Image](https://image.intervention.io) and [Laravel's image tools](https://laravel.com/docs/13.x/images). To use those edits, install the optional dependency.

```bash [Laravel PHP]
composer require intervention/image:^4.2
```

In Laravel Rust and Laravel Go, prepare image edits before opening the watermark. See [Adding a Watermark](/transforming-media/add-a-watermark) for the placement, opacity, and resizing options in both packages.

## Finding and Verifying the Executables {#find-and-verify-the-executables}

Laravel looks for `ffmpeg` and `ffprobe` on the process's `PATH`. Your shell, web server, and queue workers may have different paths. Check the names available in your shell.

```bash
command -v ffmpeg
command -v ffprobe
```

To select particular binaries, set the paths to the executable files and choose an existing, writable temporary directory. In Docker, use paths inside the container.

```dotenv
FFMPEG_BINARIES=/opt/ffmpeg/bin/ffmpeg
FFPROBE_BINARIES=/opt/ffmpeg/bin/ffprobe
FFMPEG_TEMPORARY_FILES_ROOT=/var/tmp/media
```

In PHP configuration, the corresponding keys are `ffmpeg.binaries` and `ffprobe.binaries`. In Rust, set the `ffmpeg` and `ffprobe` paths on the engine's `Config`. In Go, set the `FFmpeg` and `FFprobe` fields of `cfg.Engine`. Test both executables as the user that runs your application. For example, the PHP setup and CI use the matching 9.0.2 binaries built by `.agents/install-ffmpeg`.

```bash
sudo -u www-data /opt/ffmpeg-9.0.2/bin/ffmpeg -version
sudo -u www-data /opt/ffmpeg-9.0.2/bin/ffprobe -version
```

Both executables must report the same numbered release. Development snapshots such as `N-120345-g1a2b3c4d5e` do not satisfy the supported version check. You may disable the check with `FFMPEG_VERIFY_VERSION=false` or the `verify_version` setting. The executables still need to start. Check the worker's write access to the temporary directory and destination disk. Rebuild any cached PHP configuration and restart your workers after changing paths.

### Diagnosing a Failure

Laravel PHP raises a `MediaException` with a `phase`, a `category`, and bounded `diagnostics`. Laravel Rust returns a `Result`. For example, `Error::Version` reports a binary version error, `Error::Io` carries a launch or filesystem error, and `Error::Process` carries the tool, exit code, and diagnostics of a failed process. Laravel Go returns an `*ffmpeg.Error`, whose kind you may compare with `errors.Is`, as in `errors.Is(err, ffmpeg.ErrProcess)`. Its `Tool`, `Code`, and `Diagnostics` fields describe a failed process.

| PHP category | What to check |
| --- | --- |
| `launch`, `version` | Executable path, shared libraries, and release numbers |
| `input`, `encoder`, `dimensions` | Whether the input is readable, the encoder is installed, and the frame dimensions meet its requirements |
| `duration`, `metadata`, `mapping` | Frame time or clip start past the end, unknown duration, or a missing track |
| `permission` | Write access to the local destination |
| `signal`, `interrupted` | A process stopped by the OS or another process, including the out-of-memory killer, or an export interrupted by a queue-worker signal |
| `exit` | Other process failures |

See [Timeouts and Retries](/running-exports/queue-conversions#timeouts-and-retries) for interrupted jobs.

> [!WARNING]
> Raw commands and unredacted diagnostics may contain credentials. Keep them out of public logs and error responses.

## Inspecting Capabilities {#inspect-capabilities}

Run `ffmpeg:doctor` from your application to check binary versions, compiled-in capabilities, and write access to the temporary directory. The command exits with a nonzero status for a missing requirement. You may repeat the `--encoder`, `--muxer`, `--filter`, `--protocol`, `--bsf`, and `--hwaccel` options.

::: code-group

```bash [Laravel PHP]
php artisan ffmpeg:doctor --encoder=libx264 --muxer=dash --filter=scale
php artisan ffmpeg:doctor --json
```

```bash [Laravel Rust]
# From the application that registered FfmpegServiceProvider
cargo run -- ffmpeg:doctor --encoder=libx264 --muxer=dash --filter=scale
cargo run -- ffmpeg:doctor --json
```

```bash [Laravel Go]
go run . ffmpeg:doctor --encoder=libx264 --muxer=dash --filter=scale
go run . ffmpeg:doctor --json
```

:::

To check the same capabilities in your application, request a fresh report from the `FFMpeg` facade or the `MediaService`. Both examples require the H.264 and AAC encoders and the DASH muxer.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$capabilities = FFMpeg::capabilities();

$capabilities->has('encoders', 'libx264');
$capabilities->require(['encoders' => ['libx264', 'aac'], 'muxers' => ['dash']]);
$capabilities->toArray();
```

```rust [Laravel Rust]
let capabilities = ffmpeg.doctor().await?;
let can_encode = capabilities.has("encoders", "libx264");
capabilities.require([("encoders", vec!["libx264", "aac"]), ("muxers", vec!["dash"])])?;
let json = serde_json::to_string(&capabilities)?;
```

```go [Laravel Go]
# import (
# 	"context"
# 	"encoding/json/v2"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context) error {
capabilities, err := ffmpeg.From(ctx).Doctor(ctx)
if err != nil {
	return err
}

canEncode := capabilities.Has("encoders", "libx264")

err = capabilities.Require(map[string][]string{
	"encoders": {"libx264", "aac"},
	"muxers":   {"dash"},
})
if err != nil {
	return err
}

report, err := json.Marshal(capabilities)
# 	_, _ = canEncode, report
# 	return err
# }
```

:::

For a synchronous Rust application, the `Ffmpeg::doctor` method returns the same report. A Go program outside Laravel may call `Doctor` on an `*ffmpeg.Engine`.

> [!NOTE]
> Compiled-in hardware support does not prove device access, driver compatibility, or encoder usability.

## Laravel Boost {#laravel-boost}

The Laravel PHP package includes [Laravel Boost](https://laravel.com/docs/13.x/boost) guidelines and a `developing-laravel-ffmpeg` skill, so AI agents write version 9 code for Laravel FFmpeg. For a new installation, select the package at the `boost:install` prompt.

```bash [Laravel PHP]
php artisan boost:install
```

To add the guidelines to an existing installation, run the update command with discovery enabled.

```bash [Laravel PHP]
php artisan boost:update --discover
```

Both prompts require a terminal. During a noninteractive installation, Boost installs guidance only for packages listed in `boost.json`. The update command may report success even after skipping a package. Add this entry to your existing `packages` list before running the installer.

```json [Laravel PHP]
{
    "packages": ["pbmedia/laravel-ffmpeg"]
}
```

Then run the `boost:install` command without interaction. Later `boost:update` runs keep the guidance installed:

```bash [Laravel PHP]
php artisan boost:install --no-interaction
```

To verify the installation, look for the package heading in your agent's guidelines file, such as `AGENTS.md` or `CLAUDE.md`.

```bash [Laravel PHP]
grep 'pbmedia/laravel-ffmpeg/core' AGENTS.md
```

A missing `=== pbmedia/laravel-ffmpeg/core rules ===` heading means Boost skipped the package. Check `boost.json` and run the installer again. Laravel Rust and Laravel Go don't include a Boost installer.

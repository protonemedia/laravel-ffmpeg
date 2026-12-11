# Configuration and Security

Laravel FFmpeg checks the options you pass to each input, output, or process. The `inspect` method shows the arguments an export would use without running it. See [Publishing the Configuration](/installation#publishing-the-configuration) to configure the package in your application.

> [!WARNING]
> Use operating-system isolation and resource limits for untrusted media. Output validation alone does not isolate a worker.

## Option Restrictions {#option-restrictions}

Pass options in their intended scope. In Laravel PHP, use the `inputOptions` argument and the `globalOptions` and `outputOptions` methods. In Laravel Rust, use `with_input_options`, `global_options`, and `output_options`. In Laravel Go, use `WithInputOptions`, `GlobalOptions`, and `OutputOptions`. The package reports the rejected option when a flag is unavailable in that scope.

To allow additional raw options from trusted application code, set `restrict_options` to `false`. In a PHP application, change this key in `config/laravel-ffmpeg.php`. In a Rust application, the example uses the application builder `app` where you registered `FfmpegServiceProvider`. In a Go application, change the setting in the function you pass to `ffmpeg.New` in `bootstrap/app.go`.

::: code-group

```php [Laravel PHP]
return [
    // Other package settings...
    'restrict_options' => false,
];
```

```rust [Laravel Rust]
use laravel_ffmpeg::laravel::LaravelConfig;

# let app = laravel::Application::configure();
let app = app.with_config(|config, _| {
    config.section_mut::<LaravelConfig>().engine.restrict_options = false;
});
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# var _ =
ffmpeg.New(func(cfg *ffmpeg.LaravelConfig) {
	cfg.Engine.RestrictOptions = false
})
```

:::

For standalone Rust processing, set `Config::restrict_options` on the engine. For standalone Go processing, set `RestrictOptions` on the `ffmpeg.Config` you pass to `ffmpeg.NewEngineWith`. Both packages retain control of the binary, input and output filenames, progress stream, mappings, and filter flags such as `-i`, `-map`, and `-progress`. Pass encoder settings through the track API. PHP's `videoOptions` and `audioOptions` retain their list of supported options but skip value checks in unrestricted mode. The track builders of Rust and Go continue to validate their option values.

> [!WARNING]
> Unrestricted options may write files anywhere the worker has permission. For example, `-vstats_file` selects a statistics file. Laravel PHP also accepts `-passlogfile` in unrestricted mode. Laravel Rust and Laravel Go reserve this flag for two-pass encoding.

## Credential Redaction {#credential-redaction}

Laravel Rust and Laravel Go redact credentials by default. Laravel PHP leaves redaction off by default, so set the following environment variable for your PHP web application and workers to enable it.

```dotenv
FFMPEG_REDACT_CREDENTIALS=true
```

To keep credentials in the reports of Laravel Rust or Laravel Go, such as while debugging a signed URL on your own machine, you may set the variable to `false`. FFmpeg's diagnostics may repeat signed URLs and tokens, so keep redaction on in production.

Laravel PHP reads this setting through the `redact_credentials` key in `config/laravel-ffmpeg.php`. Laravel Rust reads it into `Config::redact_credentials`, and Laravel Go into `Config.RedactCredentials`. Laravel PHP uses different placeholders in its reports.

| Output | Laravel PHP | Laravel Rust and Laravel Go |
| --- | --- | --- |
| Commands and diagnostics | `MediaException` diagnostics, process summaries, and analysis redact a direct HTTP URL as `[url]` and an RTSP URL as `[rtsp]`. | The runner replaces complete HTTP, HTTPS, and RTSP URLs with `[url]` in diagnostics and recorded commands. It also removes recognized credentials and sensitive query values from stderr. RTSP snapshots always enable redaction. |
| Probe output | The `probe` and `probeQuery` methods use input placeholders such as `[input:0]` for staged paths and direct URLs. | Probe results replace occurrences of the complete input and label the source. With redaction enabled, the probe also removes URL credentials and sensitive query values from string fields. |
| Query values | The whole query becomes `[query]`. Sensitive values become `[redacted]`, including RTSP passwords and the `user:password` pair. | In probe output, the whole query becomes `[query]`. Encoded and decoded sensitive values, usernames, and passwords become `[redacted]`. |

For probe metadata, every package recognizes query names containing `token`, `sig`, `key`, `auth`, `pass`, `secret`, `credential`, or `policy`, and raw values at least 16 bytes long. PHP applies replacements longest first in raw and decoded form. It leaves shorter values with other names, such as `dl=1`, and standalone RTSP usernames intact. The PHP `analyze` method also applies these replacements to its output.

> [!WARNING]
> Redaction changes what the package reports. A direct signed URL is still visible in the operating system's process arguments.

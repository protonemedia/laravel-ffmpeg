# Composing Multiple Inputs and Outputs

You may render several outputs together and give each its own filters, stream maps, codecs and destination. Resources such as color lookup tables are staged privately for FFmpeg.

## Configuring Each Output {#configuring-each-output}

This example applies a LUT before resizing each output, then publishes the two renditions to different disks. In Rust, `source` is a reference to the input's `DiskPath`. In Go, `source` is the input's `ffmpeg.DiskPath`.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\ExportOutput;

// $media is an opened video on a Laravel disk.
$look = FFMpeg::disk('assets')
    ->open('looks/grade.cube');

$media->export()
    ->output('full.mp4', fn (ExportOutput $out) => $out
        ->lut3d($look)
        ->resize(width: 1920)
        ->video('libx264')
        ->audio('aac')
        ->toDisk('videos'))
    ->output('preview.mp4', fn (ExportOutput $out) => $out
        ->lut3d($look)
        ->resize(width: 640)
        ->video('libx264')
        ->audio('aac')
        ->toDisk('previews'))
    ->save();
```

```rust [Laravel Rust]
use laravel_ffmpeg::export::Output;
use laravel_ffmpeg::laravel::composition_recipe::{
    CompositionPlan, Resource, ResourceFilter,
};
use laravel_ffmpeg::laravel::DiskPath;

let look = DiskPath::new("assets", "looks/grade.cube")?;
let mut plan = CompositionPlan::new(source.clone())
    .resource("look", Resource::File { path: look })?;

for (disk, name, width) in [("videos", "full.mp4", 1920), ("previews", "preview.mp4", 640)] {
    let output = Output::default()
        .width(width)
        .video("libx264")
        .audio("aac")
        .to_disk(disk, name)?
        .before_filters(ResourceFilter::Lut3d { name: "look".into() });
    plan = plan.output(output);
}
let result = plan.run().await?;
```

```go [Laravel Go]
package lessons

import (
	"context"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
)

func Renditions(ctx context.Context, source ffmpeg.DiskPath) (*ffmpeg.DiskExportResult, error) {
	look, err := ffmpeg.NewDiskPath("assets", "looks/grade.cube")
	if err != nil {
		return nil, err
	}
	plan := ffmpeg.NewCompositionPlan(source).
		Resource("look", ffmpeg.FileResource(look))

	for _, rendition := range []struct {
		disk, name string
		width      int
	}{{"videos", "full.mp4", 1920}, {"previews", "preview.mp4", 640}} {
		output, err := ffmpeg.NewOutput().
			Width(rendition.width).
			Video("libx264").
			Audio("aac").
			ToDisk(rendition.disk, rendition.name)
		if err != nil {
			return nil, err
		}
		plan.Output(output.BeforeFilters(ffmpeg.LUT3DFilter("look")))
	}

	return plan.Run(ctx)
}
```

:::

PHP configures each destination in its `output` closure. Rust's `CompositionOutput::before_filters` and Go's `BeforeFilters` place a resource filter before the output recipe. Their `filter` and `Filter` methods place one after the recipe. Each group preserves registration order.

For local Rust files, pass a filesystem path and an `Output` to `with_output` for each destination, then call `save_outputs`. In Go, use `WithOutput` and `SaveOutputs`. You may also configure each local output with the `output` closure.

An application that injects `MediaService` may pass the same disk plan to `compose` or `queue_composition`.

To grade the input once before branching, you may use a named resource and `split` in a local or PHP graph. Rust queue graphs accept self-contained operations. A portable composition attaches its LUT to each output with `ResourceFilter::Lut3d` in Rust or `ffmpeg.LUT3DFilter` in Go.

## Custom Filter Graphs {#custom-filter-graphs}

This graph overlays a logo, then branches the result for a second size. The full rendition retains the original audio and metadata. The preview contains video only and drops its metadata and chapters.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\ExportOutput;

// $media is an opened video on a Laravel disk.
$export = $media->export();

$image = FFMpeg::disk('assets')
    ->open('logo.png');

$logo = $export->addInput($image);

$result = $export
    ->filterComplex('[0:v]['.$logo.':v]overlay=x=W-w-20:y=H-h-20,split[full][small];[small]scale=640:360[preview]')
    ->output('full.mp4', fn (ExportOutput $out) => $out
        ->map('[full]')
        ->map('0:a:0?')
        ->video('libx264')
        ->audio('copy')
        ->metadataFrom(0)
        ->chaptersFrom(null)
        ->toDisk('videos'))
    ->output('preview.mp4', fn (ExportOutput $out) => $out
        ->map('[preview]')
        ->video('libx264')
        ->withoutMetadata(chapters: true)
        ->toDisk('previews'))
    ->save();
```

```rust [Laravel Rust]
use laravel_ffmpeg::export::Output;
use laravel_ffmpeg::laravel::{DiskPath, composition_recipe::CompositionPlan};

let full = Output::default()
    .video("libx264")
    .audio("copy")
    .to_disk("videos", "full.mp4")?
    .map("[full]")
    .map("0:a:0?")
    .metadata_from(Some(0))
    .chapters_from(None);

let preview = Output::default()
    .video("libx264")
    .to_disk("previews", "preview.mp4")?
    .map("[preview]")
    .metadata_from(None)
    .chapters_from(None);

let plan = CompositionPlan::new(source.clone())
    .input(DiskPath::new("assets", "logo.png")?)
    .filter_complex(concat!(
        "[0:v][1:v]overlay=x=W-w-20:y=H-h-20,split[full][small];",
        "[small]scale=640:360[preview]",
    ))
    .output(full)
    .output(preview);
let result = plan.run().await?;
```

```go [Laravel Go]
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(ctx context.Context, source ffmpeg.DiskPath) error {
full, err := ffmpeg.NewOutput().
	Video("libx264").
	Audio("copy").
	ToDisk("videos", "full.mp4")
if err != nil {
	return err
}
full.Map("[full]").
	Map("0:a:0?").
	MetadataFrom(new(0)).
	ChaptersFrom(nil)

preview, err := ffmpeg.NewOutput().
	Video("libx264").
	ToDisk("previews", "preview.mp4")
if err != nil {
	return err
}
preview.Map("[preview]").
	MetadataFrom(nil).
	ChaptersFrom(nil)

logo, err := ffmpeg.NewDiskPath("assets", "logo.png")
if err != nil {
	return err
}

result, err := ffmpeg.NewCompositionPlan(source).
	Input(logo).
	FilterComplex("[0:v][1:v]overlay=x=W-w-20:y=H-h-20,split[full][small];" +
		"[small]scale=640:360[preview]").
	Output(full).
	Output(preview).
	Run(ctx)
# 	_ = result
# 	return err
# }
```

:::

Inputs are numbered in insertion order, starting at zero. PHP's `addInput`, the local Rust builder's `add_input`, and Go's `AddInput` return the new index. In the Rust and Go disk plans, the logo is input `1`. Call `map` on the output returned by `to_disk` to select streams from additional inputs or labels from the graph. You may run the plan with `run` or defer publication with `queue`. Go names them `Run` and `Queue`.

A multi-input graph needs explicit output maps and a metadata and chapter policy for each output. Each output label is consumed once. Use `split` for video branches and `asplit` for audio. Repeated graph calls append chains separated by a semicolon. For a local or PHP graph, declare files with `resource` and use the placeholder as the entire option value, as in `lut3d=file={{look}}`.

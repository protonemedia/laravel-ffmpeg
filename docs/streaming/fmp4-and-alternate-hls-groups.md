# fMP4 and Alternate HLS Groups

A group lets several video variants share one set of audio tracks or subtitles. Each variant refers to the group by name, and the player offers its renditions as language choices.

## Packaging Renditions

To package a lesson as fragmented MP4, you may enable `fmp4` and define the group's tracks alongside its variants. This example expects two audio streams and an English subtitle stream in the opened lesson video.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\HlsVariant;

// $media is the opened lesson video.
$result = $media->hls(segmentDuration: 6)
    ->fmp4()
    ->video('libx264', bitrate: '2500k')
    ->twoPass()
    ->variant('360p', fn (HlsVariant $variant) => $variant
        ->resize(height: 360)
        ->video(bitrate: '800k')
        ->audioGroup('sound')
        ->subtitleGroup('captions'))
    ->variant('720p', fn (HlsVariant $variant) => $variant
        ->resize(height: 720)
        ->audioGroup('sound')
        ->subtitleGroup('captions'),
        playlist: 'video/720p/index.m3u8', segments: 'video/720p/part-%03d.m4s',
        init: 'video/720p/start.mp4')
    ->audioRendition('sound', 'English', fn (HlsVariant $rendition) => $rendition
        ->map('0:a:0')
        ->audio('aac', bitrate: '128k'), language: 'en', default: true)
    ->audioRendition('sound', 'Español', fn (HlsVariant $rendition) => $rendition
        ->map('0:a:1')
        ->audio('aac', bitrate: '128k'), language: 'es')
    ->subtitleRendition('captions', 'English', fn (HlsVariant $rendition) => $rendition
        ->map('0:s:0'), language: 'en', default: true)
    ->toDisk('streams')
    ->save('lesson/master.m3u8');

$result->audioRendition('sound', 'English')
    ->playlist();

$result->subtitleRendition('captions', 'English')
    ->files();

$result->files()
    ->where('role', 'hls-init');
```

```rust [Laravel Rust]
use laravel_ffmpeg::ArtifactRole;
use laravel_ffmpeg::streaming::{HlsPaths, HlsVariant, Rendition};

let low = HlsVariant::new("360p", 800_000)
    .height(360)
    .audio_group("sound")
    .subtitle_group("captions");
let high = HlsVariant::new("720p", 2_500_000)
    .height(720)
    .audio_group("sound")
    .subtitle_group("captions")
    .paths(HlsPaths::default()
        .playlist("video/720p/index.m3u8")
        .segments("video/720p/part-%03d.m4s")
        .init("video/720p/start.mp4"));

let english = Rendition::audio("sound", "English", "0:a:0")
    .language("en")
    .default_selection(true);
let spanish = Rendition::audio("sound", "Español", "0:a:1")
    .language("es");
let captions = Rendition::subtitles("captions", "English", "0:s:0")
    .language("en")
    .default_selection(true);

let master = "streams/lesson/master.m3u8";
let result = media.hls(6.0)
    .fmp4()
    .two_pass()
    .variant(low)
    .variant(high)
    .rendition(english)
    .rendition(spanish)
    .rendition(captions)
    .save(master)?;
let english_audio = result.artifacts.audio_rendition("sound", "English")?.playlist();
let subtitles = result.artifacts.subtitle_rendition("captions", "English")?;
let subtitle_files = subtitles.files();
let init_files = result.artifacts.files().iter().filter(|f| f.role == ArtifactRole::Initialization);
```

```go [Laravel Go]
package lessons

import ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"

func PublishGroups(media *ffmpeg.Media) error {
	low := ffmpeg.NewHLSVariant("360p", 800_000).
		Height(360).
		AudioGroup("sound").
		SubtitleGroup("captions")
	high := ffmpeg.NewHLSVariant("720p", 2_500_000).
		Height(720).
		AudioGroup("sound").
		SubtitleGroup("captions").
		Paths(ffmpeg.HLSPaths{
			Playlist: "video/720p/index.m3u8",
			Segments: "video/720p/part-%03d.m4s",
			Init:     "video/720p/start.mp4",
		})

	english := ffmpeg.AudioRendition("sound", "English", "0:a:0").
		Language("en").
		Default(true)
	spanish := ffmpeg.AudioRendition("sound", "Español", "0:a:1").
		Language("es")
	captions := ffmpeg.SubtitleRendition("captions", "English", "0:s:0").
		Language("en").
		Default(true)

	result, err := media.HLS(6).
		FMP4().
		TwoPass().
		Variant(low).
		Variant(high).
		Rendition(english).
		Rendition(spanish).
		Rendition(captions).
		Save("streams/lesson/master.m3u8")
	if err != nil {
		return err
	}

	audio, err := result.Artifacts.AudioRendition("sound", "English")
	if err != nil {
		return err
	}
	englishAudio, _ := audio.Playlist()

	subtitles, err := result.Artifacts.SubtitleRendition("captions", "English")
	if err != nil {
		return err
	}
	subtitleFiles := subtitles.Files()

	var initFiles []ffmpeg.Artifact[string]
	for _, file := range result.Artifacts.Files() {
		if file.Role == ffmpeg.RoleInitialization {
			initFiles = append(initFiles, file)
		}
	}
# 	_, _, _ = englishAudio, subtitleFiles, initFiles

	return nil
}
```

:::

Each variant group must match a declared rendition. Each rendition maps one stream of its declared type. The variants and their renditions must cover the same clip. The exporter encodes each audio rendition once and uses the group in place of muxed audio. The audio rendition constructors of Rust and Go default to AAC at 128,000 bits per second. A group may have one default rendition, with autoselection enabled.

Each audio or video playlist has its own initialization file and `.m4s` segments. Both must be available before its playlist is served. You may look up a rendition by group and display name even with custom file paths. Playlist URL resolvers handle alternate playlists, and media resolvers handle initialization files. See [Customizing Raw HLS Responses](/streaming/customize-raw-hls-responses).

> [!NOTE]
> Fragmented MP4 and alternate subtitles require clear HLS output. The exporter supports AES-128 encryption for MPEG-TS presentations without alternate subtitles.

## Adding Subtitles From a File

To add captions from an SRT file, open it as an additional input and map its subtitle stream. The original media is input 0, so its first additional input is 1.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\HlsVariant;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// $media is the opened lesson video.
$export = $media->hls();

$captions = $export->addInput(FFMpeg::disk('subtitles')->open('lesson.en.srt'));

$export->variant('720p', fn (HlsVariant $variant) => $variant
        ->map('0:v:0')
        ->map('0:a:0')
        ->subtitleGroup('captions'))
    ->subtitleRendition('captions', 'English', fn (HlsVariant $rendition) => $rendition
        ->map("{$captions}:s:0"), language: 'en', default: true)
    ->metadataFrom(0)
    ->chaptersFrom(0)
    ->save('lesson/master.m3u8');
```

```rust [Laravel Rust]
use laravel_ffmpeg::streaming::{HlsVariant, Rendition};

let subtitles = media.engine.open("subtitles/lesson.en.srt");
let video = HlsVariant::new("720p", 2_500_000)
    .video_map("0:v:0")
    .audio_map("0:a:0")
    .subtitle_group("captions");

let captions = Rendition::subtitles("captions", "English", "1:s:0")
    .language("en")
    .default_selection(true);

media.hls(6.0)
    .add_input(subtitles)
    .variant(video)
    .rendition(captions)
    .save("lesson/master.m3u8")?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _(media *ffmpeg.Media, engine *ffmpeg.Engine) error {
subtitles := engine.Open("subtitles/lesson.en.srt")
video := ffmpeg.NewHLSVariant("720p", 2_500_000).
	VideoMap("0:v:0").
	AudioMap("0:a:0").
	SubtitleGroup("captions")

captions := ffmpeg.SubtitleRendition("captions", "English", "1:s:0").
	Language("en").
	Default(true)

_, err := media.HLS(6).
	AddInput(subtitles).
	Variant(video).
	Rendition(captions).
	Save("lesson/master.m3u8")
# 	return err
# }
```

:::

PHP's `addInput` returns the input index, and this example explicitly copies metadata and chapters from input 0. Rust's `add_input` and Go's `AddInput` return the builder and keep FFmpeg's normal metadata and chapter behavior.

Each subtitle rendition contains one WebVTT segment spanning the timed media. A standalone SRT file doesn't set the playback duration. PHP requires a known duration without a complex timing graph and checks that variants sharing a subtitle group have aligned clocks. Rust and Go take the duration and MPEG-TS timestamp from the first encoded variant. Keep every variant using those subtitles on the same timeline, particularly when using a custom filter graph.

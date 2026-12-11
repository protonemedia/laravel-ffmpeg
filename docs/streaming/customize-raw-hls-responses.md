# Customizing Raw HLS Responses

Your application may render an existing playlist with its own playback URLs. First authorize the lesson and get the playlist path from its stored inventory. The resolver receives each original URI, the containing playlist and the resolved local target.

## Rewriting References

A typical controller sends child playlists to a lesson route, signs media URLs for a short time and looks up keys by the original URI. An HTTP, HTTPS or root-relative URI has no local target.

::: code-group

```php [Laravel PHP]
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

// Inside an authorized controller: $lesson comes from route model binding,
// $path from its stored inventory, and keys() is your own relationship.
return FFMpeg::disk('streams')
    ->playlist($path)
    ->playlistUrlsUsing(fn (?string $target, string $source, string $uri) => $target === null
        ? $uri
        : route('lesson.playlist', ['lesson' => $lesson->id, 'path' => $target]))
    ->mediaUrlsUsing(fn (?string $target, string $source, string $uri) => $target === null
        ? $uri
        : Storage::disk('streams')
            ->temporaryUrl($target, now()->addMinutes(10)))
    ->keyUrlsUsing(function (?string $target, string $source, string $uri) use ($lesson) {
        $key = $lesson->keys()
            ->where('playlist_uri', $uri)
            ->firstOrFail();

        return route('lesson.key', ['lesson' => $lesson->id, 'key' => $key->id]);
    });
```

```rust [Laravel Rust]
use laravel::http::Response;
use laravel_ffmpeg::{Result, streaming::{HlsPlaylist, ResourceKind}};

fn render_authorized_playlist(
    playlist: &HlsPlaylist,
    playlist_url: impl Fn(&str) -> Result<String>,
    media_url: impl Fn(&str) -> Result<String>,
    key_url: impl Fn(&str, &str) -> Result<String>,
) -> laravel::Result<Response> {
    let text = playlist.get(|reference| {
        if reference.kind == ResourceKind::Key {
            return key_url(reference.source, reference.original);
        }
        let Some(target) = &reference.target else {
            return Ok(reference.original.to_owned());
        };
        match reference.kind {
            ResourceKind::Playlist => playlist_url(target),
            _ => media_url(target),
        }
    })?;
    Ok(Response::new(text)
        .with_header("content-type", "application/vnd.apple.mpegurl")
        .with_header("cache-control", "private, no-store"))
}
```

```go [Laravel Go]
package playback

import (
	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	"go.laravel.com/web"
)

func RenderAuthorizedPlaylist(
	playlist *ffmpeg.HLSPlaylist,
	playlistURL func(target string) (string, error),
	mediaURL func(target string) (string, error),
	keyURL func(source, original string) (string, error),
) *web.Response {
	text, err := playlist.Get(func(reference ffmpeg.PlaylistReference) (string, error) {
		if reference.Kind == ffmpeg.ResourceKey {
			return keyURL(reference.Source, reference.Original)
		}
		if reference.Target == "" {
			return reference.Original, nil
		}
		if reference.Kind == ffmpeg.ResourcePlaylist {
			return playlistURL(reference.Target)
		}

		return mediaURL(reference.Target)
	})
	if err != nil {
		return web.Fail(err)
	}

	return web.Text(text).
		WithHeader("Content-Type", "application/vnd.apple.mpegurl").
		WithHeader("Cache-Control", "private, no-store")
}
```

:::

PHP's playlist implements `Responsable` and sends the HLS content type with `private, no-store`. The Rust and Go examples build that HTTP response explicitly. Their resolvers run synchronously. To use an asynchronous disk URL provider, prepare the signed URLs before rendering.

> [!WARNING]
> Keep signatures and key lookups scoped to the authorized lesson. A download route that accepts an arbitrary disk path would bypass that check. Your application handles authorization, CORS and cache policy on these routes. For signed URLs and private named disks managed by the package, see [Serving Protected HLS](/streaming/serve-protected-hls-with-laravel).

## Reading Playlists

The `get` method renders one playlist. To follow local child playlists too, use `all`. Its result contains rendered text keyed by each playlist's original storage path.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$playlist = FFMpeg::disk('streams')
    ->playlist('lessons/42/master.m3u8');

$text = $playlist->get(); // Selected playlist only.
$all = $playlist->all();  // Local playlists keyed by their original disk paths.
```

```rust [Laravel Rust]
use laravel_ffmpeg::streaming::HlsPlaylist;

let playlist = HlsPlaylist::new("streams", "lessons/42/master.m3u8")?;
let text = playlist.get(|reference| Ok(reference.original.to_owned()))?;
let all = playlist.all(|reference| Ok(reference.original.to_owned()))?;
```

```go [Laravel Go]
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# )
#
# func _() error {
playlist, err := ffmpeg.NewHLSPlaylist("streams", "lessons/42/master.m3u8")
if err != nil {
	return err
}

unchanged := func(reference ffmpeg.PlaylistReference) (string, error) { return reference.Original, nil }
text, err := playlist.Get(unchanged)
if err != nil {
	return err
}
all, err := playlist.All(unchanged)
# 	_, _ = text, all
# 	return err
# }
```

:::

PHP opens the playlist on its disk. Rust's `HlsPlaylist::new` and Go's `ffmpeg.NewHLSPlaylist` take the local root directory and relative playlist key. A resolver that returns the original URI leaves the references intact.

Rendering limits both the size of each local playlist and the number of playlists it follows. It never follows external URLs or reads media or key bytes. Each call invokes the resolver anew, so it may issue fresh signatures.

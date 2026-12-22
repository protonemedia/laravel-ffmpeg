# Serving Protected HLS

A signed playback route verifies the URL and checks the viewer's access on every request. It serves only playlists, segments and keys recorded in a trusted inventory. This lets you keep the media on private storage and apply the lesson's existing access policy.

## Storing the Playback Inventory {#storing-the-playback-inventory}

Add a JSON `hls_playback` column to the lessons table. Make it nullable while a lesson is awaiting publication. The model stores a PHP array, a Rust `DiskInventory`, or a Go `*ffmpeg.DiskInventory` containing named media objects and any separate key locations.

::: code-group

```php [Laravel PHP]
use Illuminate\Database\Eloquent\Model;

class Lesson extends Model
{
    protected function casts(): array
    {
        return ['hls_playback' => 'array'];
    }
}
```

```rust [Laravel Rust]
use laravel::{db::Json, model::model};
use laravel_ffmpeg::playback::DiskInventory;

#[model]
pub struct Lesson {
    pub id: i64,
    pub owner_id: i64,
    #[serde(skip)]
    pub hls_playback: Option<Json<DiskInventory>>,
}
```

```go [Laravel Go]
package models

import (
	"time"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	"go.laravel.com/db"
)

type Lesson struct {
	ID          int64                           `json:"id"`
	OwnerID     int64                           `json:"owner_id"`
	HLSPlayback *db.JSON[*ffmpeg.DiskInventory] `json:"-"`
	CreatedAt   time.Time                       `json:"created_at"`
	UpdatedAt   time.Time                       `json:"updated_at"`
}
```

:::

After the export publishes successfully, save the inventory on the lesson. The media and key disks should be private and accessible to every server handling playback requests.

::: code-group

```php [Laravel PHP]
// $result is the HlsExportResult returned by save(), and $lesson is a Lesson model.
$lesson->hls_playback = $result->playback()
    ->toArray();

$lesson->save();
```

```rust [Laravel Rust]
use laravel::{db::Json, model::update};
use laravel_ffmpeg::laravel::DiskExportResult;
use crate::models::Lesson;

async fn store_playback(mut lesson: Lesson, result: DiskExportResult) -> laravel::Result<()> {
    let descriptor = result.playback
        .ok_or_else(|| laravel::Error::msg("Export has no HLS playback inventory"))?;
    update!(lesson { hls_playback: Some(Json(descriptor)) }).await?;
    Ok(())
}
```

```go [Laravel Go]
# package lessons
#
# import (
# 	"context"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/db"
# 	"go.laravel.com/model"
#
# 	"app/models"
# )
#
func StorePlayback(ctx context.Context, lesson *models.Lesson, result *ffmpeg.DiskExportResult) error {
	if result.Playback == nil {
		return ffmpeg.Invalid("Export has no HLS playback inventory")
	}

	return model.Update(ctx, lesson, db.Values{"hls_playback": db.NewJSON(result.Playback)})
}
```

:::

A PHP export returns the root playback inventory through `playback`. Rust's `MediaService` returns the named-disk descriptor in `DiskExportResult::playback`, and Go's in the `Playback` field of `*ffmpeg.DiskExportResult`. Load the descriptor from trusted application storage and keep it out of public model responses. For example, the Rust model uses `#[serde(skip)]`, and the Go model tags the field `json:"-"`.

A variant-specific inventory includes every key the player needs, even when shared keys belong to the parent export's file list. See [Watermarks and Variant Selection](/streaming/adaptive-hls-and-encryption#watermarks-and-variant-selection).

## Registering Playback Routes {#registering-playback-routes}

Define how to find the lesson's inventory and authorize the viewer. PHP requires an authorization callback and doesn't infer model bindings from it. Bind each model parameter explicitly in the `boot` method of the PHP application's `AppServiceProvider`. In Rust and Go, implement `PlaybackModel` on the lesson. These examples use your application's existing view policy.

::: code-group

```php [Laravel PHP]
use App\Models\Lesson;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use ProtoneMedia\LaravelFFMpeg\Http\HlsPresentation;
use ProtoneMedia\LaravelFFMpeg\Support\Hls;

Route::model('lesson', Lesson::class);

Hls::define('lesson',
    resolve: fn (Lesson $lesson) => HlsPresentation::fromArray($lesson->hls_playback),
    authorize: fn (Lesson $lesson) => Gate::authorize('view', $lesson),
);
```

```rust [Laravel Rust]
use laravel::{http::Request, Result};
use laravel_ffmpeg::playback::{DiskInventory, PlaybackModel};
use crate::{models::Lesson, policies::LessonPolicy};

impl PlaybackModel for Lesson {
    async fn authorize_playback(&self, request: &Request) -> Result<()> {
        request.authorize(LessonPolicy::view, self).await
    }

    fn playback_inventory(&self) -> Option<&DiskInventory> {
        self.hls_playback.as_ref().map(|json| &json.0)
    }
}
```

```go [Laravel Go]
# package models
#
# import (
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/auth"
# 	"go.laravel.com/db"
# 	"go.laravel.com/web"
#
# 	"app/policies"
# 	app "app/models"
# )
#
# type Lesson app.Lesson
#
# var _ = db.NewJSON[int]
#
func (l Lesson) AuthorizePlayback(r *web.Request) error {
	lesson := app.Lesson(l)

	return auth.Authorize(r, policies.ViewLesson(&lesson))
}

func (l Lesson) PlaybackInventory() *ffmpeg.DiskInventory {
	if l.HLSPlayback == nil {
		return nil
	}

	return l.HLSPlayback.V
}
```

:::

The Rust route binds the model once per signed request using its configured route key. The policy and inventory accessor receive that same lesson. A missing lesson or an authorized lesson awaiting publication returns 404. For a custom Rust inventory service, implement `PlaybackSource` and register it in the container.

Go has no trait for route binding, so `ffmpeg.ModelPlayback` takes the function that loads the lesson, such as `model.FromRoute[models.Lesson]`, and runs it once per signed request. `model.FromRoute` reads the `{lesson}` parameter, which it names after the model. You may pass another parameter name as the second argument to `ffmpeg.ModelPlayback`. A missing lesson or one awaiting publication returns 404 there too. For a custom Go inventory service, implement `ffmpeg.PlaybackSource` and pass it to `ffmpeg.StaticPlayback`, or write a resolver function of your own.

### Mounting the Route

Mount the playback handler under the lesson's URL. The PHP controller supports `route:cache` and defaults to the `web` and `auth` middleware. For Rust and Go, choose the middleware group for the application's authentication scheme. In Go, name the route returned by `ffmpeg.PlaybackRoutes`, because `ffmpeg.PlaybackURL` signs URLs for that name.

::: code-group

```php [Laravel PHP]
use ProtoneMedia\LaravelFFMpeg\Support\Hls;

Hls::routes('/lessons/{lesson}/hls', name: 'lessons.hls', playback: 'lesson');
```

```rust [Laravel Rust]
use laravel::Application;
use laravel_ffmpeg::playback;
use crate::models::Lesson;

let app = Application::configure()
    .with_routing(|routing, _| {
        routing.web(|router| {
            playback::routes::<Lesson>(router, "/lessons/{lesson}/hls");
        });
    })
    .create();
```

```go [Laravel Go]
package bootstrap

import (
	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	laravel "go.laravel.com"
	"go.laravel.com/config"
	"go.laravel.com/model"
	"go.laravel.com/routing"

	"app/models"
)

func Options() laravel.Options {
	return laravel.Options{
		Packages: []laravel.Package{ffmpeg.New()},
		Routes: laravel.Routes{
			Web: func(route *routing.Router, _ *config.Config) {
				ffmpeg.PlaybackRoutes(route, "/lessons/{lesson}/hls",
					ffmpeg.ModelPlayback(model.FromRoute[models.Lesson]),
				).Name("lessons.hls")
			},
		},
	}
}
```

:::

Place the PHP registration in `routes/web.php` and keep closures out of the route action. To use Sanctum, you may pass `middleware: ['api', 'auth:sanctum']`. With only `middleware: ['web']`, a signed URL is a bearer credential. Issue it from an authorized endpoint and check your policy on every request, including requests without sessions.

### Returning an Authentication Error

Media players generally need an HTTP error for guests. A PHP authentication redirect sends the player to HTML and may fail with a 500 error in a new application without a named `login` route. The Sanctum authentication middleware may also redirect requests that expect HTML. To return 401 for playback, configure the PHP guest redirect in `bootstrap/app.php`, or check authentication in the Rust or Go playback policy.

::: code-group

```php [Laravel PHP]
use Illuminate\Http\Request;

// Inside the withMiddleware callback, which receives the $middleware configuration.
$middleware->redirectGuestsTo(
    fn (Request $request) => $request->routeIs('lessons.hls') ? null : route('login'),
);
```

```rust [Laravel Rust]
# use crate::{models::Lesson, policies::LessonPolicy};
# impl Lesson {
# async fn authorize_playback(&self, request: &laravel::http::Request) -> laravel::Result<()> {
// Inside Lesson::authorize_playback:
laravel::abort_unless(request.authenticated().await?, 401)?;
request.authorize(LessonPolicy::view, self).await
# }
# }
```

```go [Laravel Go]
# package models
#
# import (
# 	"net/http"
#
# 	"go.laravel.com/auth"
# 	"go.laravel.com/web"
#
# 	"app/policies"
# 	app "app/models"
# )
#
# type Lesson app.Lesson
#
# func (l Lesson) AuthorizePlayback(r *web.Request) error {
# 	lesson := app.Lesson(l)
#
// Inside Lesson.AuthorizePlayback:
if !auth.Check(r) {
	return web.Errorf(http.StatusUnauthorized, "Unauthenticated.")
}

return auth.Authorize(r, policies.ViewLesson(&lesson))
# }
```

:::

In Rust and Go, the policy runs after the route's middleware. Choose middleware that allows a guest request to reach this check when you want the response shown here.

## Generating Playback URLs {#generating-playback-urls}

Authorize the viewer before issuing the entry URL. In every example, the URL expires after ten minutes. PHP defaults to 30 minutes when you omit `expires`. Rust requires a duration or an absolute deadline. Go's `ffmpeg.PlaybackURL` takes the route name and an absolute deadline.

::: code-group

```php [Laravel PHP]
// $lesson is resolved by route model binding.
Gate::authorize('view', $lesson);

$url = Hls::url('lessons.hls', ['lesson' => $lesson], expires: now()->addMinutes(10));
```

```rust [Laravel Rust]
use laravel::{http::Request, Result};
use laravel_ffmpeg::playback;
use std::time::Duration;
use crate::{models::Lesson, policies::LessonPolicy};

async fn issue_url(request: &Request, lesson: &Lesson) -> Result<String> {
    request.authorize(LessonPolicy::view, lesson).await?;
    let id = lesson.id.to_string();
    playback::url::<Lesson>(&[("lesson", &id)], Duration::from_secs(600))
}
```

```go [Laravel Go]
# package lessons
#
# import (
# 	"strconv"
# 	"time"
#
# 	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
# 	"go.laravel.com/auth"
# 	"go.laravel.com/date"
# 	"go.laravel.com/web"
#
# 	"app/models"
# 	"app/policies"
# )
#
func IssueURL(r *web.Request, lesson *models.Lesson) (string, error) {
	if err := auth.Authorize(r, policies.ViewLesson(lesson)); err != nil {
		return "", err
	}

	return ffmpeg.PlaybackURL(r, "lessons.hls", date.Now(r).Add(10*time.Minute), map[string]string{
		"lesson": strconv.FormatInt(lesson.ID, 10),
	})
}
```

:::

Use the route-key value for the model. The entry URL ends in `index.m3u8`, such as `/lessons/42/hls/index.m3u8`. Child URLs retain their file extensions so players such as Video.js and Android Media3 recognize the presentation. FFmpeg reads these URLs without extra input options.

Each child playlist, segment, initialization file and key receives a signed URL with the original deadline. Signed query values such as grants carry over. Route parameters take precedence over a query value with the same name.

### Serving Media and Keys

Each GET, HEAD and byte-range request checks the signature and the viewer's current authorization. The controller resolves opaque resource IDs from the inventory. It sends `private, no-store` and `nosniff`. Media supports a single byte range, and each key response contains 16 raw bytes. Configure CORS and trusted proxies in your application.

> [!WARNING]
> Store the inventory server-side and keep every published generation private and immutable. Publish replacements under fresh paths, then swap the model's inventory. Signed links and AES-128 encryption control access without providing DRM.

An unsatisfiable range returns HTTP 416 with an empty body and a `Content-Range` header such as `bytes */16` for a 16-byte segment. In application tests, PHP omits `Content-Length` on this response, and Rust and Go send `Content-Length: 0`.

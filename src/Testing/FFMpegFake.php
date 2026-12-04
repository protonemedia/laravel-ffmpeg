<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\Fake;
use Illuminate\Support\Testing\Fakes\MatchesProperties;
use Illuminate\Support\Traits\ForwardsCalls;
use InvalidArgumentException;
use PHPUnit\Framework\Assert as PHPUnit;
use ProtoneMedia\LaravelFFMpeg\Execution\Workspace;
use ProtoneMedia\LaravelFFMpeg\HlsExportResult;
use ProtoneMedia\LaravelFFMpeg\LiveHlsResult;
use ProtoneMedia\LaravelFFMpeg\LiveHlsSource;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\PendingDashExport;
use ProtoneMedia\LaravelFFMpeg\PendingHlsExport;
use ProtoneMedia\LaravelFFMpeg\PendingHlsMerge;
use ProtoneMedia\LaravelFFMpeg\PendingLiveHls;
use ProtoneMedia\LaravelFFMpeg\Pipeline\Exportable;
use ProtoneMedia\LaravelFFMpeg\PreparedImageInput;
use ProtoneMedia\LaravelFFMpeg\Progress;
use ProtoneMedia\LaravelFFMpeg\Result;
use ProtoneMedia\LaravelFFMpeg\StillInput;
use ProtoneMedia\LaravelFFMpeg\Support\MediaOpenerFactory;
use ProtoneMedia\LaravelFFMpeg\UrlInput;
use RuntimeException;

/**
 * Answers every FFmpeg and FFprobe call with fake media and records the exports the application makes.
 *
 * @mixin MediaOpenerFactory
 */
class FFMpegFake implements Fake
{
    use ForwardsCalls, MatchesProperties;

    /**
     * The fake media of the inputs, keyed by path, URL or filename pattern.
     *
     * @var array<string, FakeMedia>
     */
    protected array $inputs = [];

    /**
     * The failures of the exports that save to the given path patterns, with the attempts left to fail.
     *
     * @var array<string, array{failure: FakeMedia, remaining: int|null}>
     */
    protected array $failures = [];

    /**
     * The names the fake FFmpeg build lists in each capability category, besides its defaults.
     *
     * @var array<string, list<string>>
     */
    protected array $capabilities = [];

    /**
     * Indicates if inputs that nothing describes should throw instead of getting the default video.
     */
    protected bool $preventStrayMedia = false;

    /**
     * The master playlist of each parallel HLS export, keyed by export ID.
     *
     * @var array<string, string>
     */
    protected array $parallel = [];

    /**
     * The exports the application saved.
     *
     * @var list<RecordedExport>
     */
    protected array $saved = [];

    /**
     * The exports the application queued.
     *
     * @var list<RecordedExport>
     */
    protected array $queued = [];

    /**
     * Create a new FFMpeg fake instance.
     *
     * @param  array<string, FakeMedia>  $inputs
     */
    public function __construct(protected readonly MediaOpenerFactory $factory, array $inputs = [])
    {
        $this->describe($inputs);
    }

    /**
     * Get the fake the FFMpeg facade resolves to, if it is faked.
     *
     * @internal
     */
    public static function active(): ?self
    {
        $container = Container::getInstance();

        if (! $container->resolved('laravel-ffmpeg')) {
            return null;
        }

        $instance = $container->make('laravel-ffmpeg');

        return $instance instanceof self ? $instance : null;
    }

    /**
     * Describe the media of the inputs that match the given patterns, ahead of earlier descriptions.
     *
     * @param  array<string, FakeMedia>  $inputs
     * @return $this
     */
    public function describe(array $inputs): static
    {
        foreach ($inputs as $pattern => $media) {
            if (! $media instanceof FakeMedia) {
                throw new InvalidArgumentException("The fake input [{$pattern}] must be described with "
                    .'FFMpeg::video(), audio(), image(), metadata() or failure().');
            }
        }

        $this->inputs = $inputs + $this->inputs;

        return $this;
    }

    /**
     * Fail the encoding of the exports that save to a path matching the given pattern.
     *
     * Without a number of times, every attempt fails. Otherwise, only that many attempts fail.
     *
     * @return $this
     */
    public function failSaving(
        string $path,
        string $category = 'exit',
        ?string $diagnostics = null,
        ?int $times = null,
    ): static {
        if ($times !== null && $times < 1) {
            throw new InvalidArgumentException('The number of failing attempts must be at least one.');
        }

        $this->failures[$path] = [
            'failure' => FakeMedia::failure(Progress::ENCODING, $category, $diagnostics),
            'remaining' => $times,
        ];

        return $this;
    }

    /**
     * List the given names in the capabilities of the fake FFmpeg build, such as a hardware encoder.
     *
     * @param  array<string, list<string>>  $capabilities
     * @return $this
     */
    public function withCapabilities(array $capabilities): static
    {
        foreach ($capabilities as $category => $names) {
            if (! in_array($category, FakeProcess::CAPABILITIES, true)) {
                throw new InvalidArgumentException("The capability category [{$category}] must be one of: "
                    .implode(', ', FakeProcess::CAPABILITIES).'.');
            }

            $this->capabilities[$category] = array_values(array_unique([
                ...$this->capabilities[$category] ?? [],
                ...$names,
            ]));
        }

        return $this;
    }

    /**
     * Get the names the fake FFmpeg build lists in the given capability category, besides its defaults.
     *
     * @return list<string>
     *
     * @internal
     */
    public function addedCapabilities(string $category): array
    {
        return $this->capabilities[$category] ?? [];
    }

    /**
     * Throw for every input that no pattern, fake upload, earlier export or real image describes.
     *
     * @return $this
     */
    public function preventStrayMedia(bool $prevent = true): static
    {
        $this->preventStrayMedia = $prevent;

        return $this;
    }

    /**
     * Get the failure of an export with the given destinations, if one of them matches a failing pattern.
     *
     * @param  list<array{disk: ?string, path: string}>  $destinations
     *
     * @internal
     */
    public function failureFor(array $destinations): ?FakeMedia
    {
        foreach ($destinations as ['path' => $path]) {
            $paths = [$path];

            // A part of a parallel HLS export saves under a private prefix, so we will also
            // match the master playlist the application passed to save the export.
            if (preg_match('~^laravel-ffmpeg/queued/([^/]+)/~', $path, $match) && isset($this->parallel[$match[1]])) {
                $paths[] = $this->parallel[$match[1]];
            }

            foreach ($this->failures as $pattern => ['failure' => $failure, 'remaining' => $remaining]) {
                $matches = array_any($paths, fn (string $candidate): bool => Str::is($pattern, $candidate));

                if ($remaining === 0 || ! $matches) {
                    continue;
                }

                if ($remaining !== null) {
                    $this->failures[$pattern]['remaining']--;
                }

                return $failure;
            }
        }

        return null;
    }

    /**
     * Get the fake media FFmpeg reads at the given path in the given workspace.
     *
     * @internal
     */
    public function mediaFor(string $path, ?Workspace $workspace): FakeMedia
    {
        $media = $workspace?->stagedMedia($path);

        // An RTSP snapshot reads the camera before the workspace stages it, so we
        // will match the patterns against the URL that FFmpeg reads directly.
        $candidates = match (true) {
            $media instanceof Media => $this->candidates($media),
            str_contains($path, '://') => [$path],
            default => [],
        };

        foreach ($candidates as $candidate) {
            foreach ($this->inputs as $pattern => $fake) {
                if (Str::is($pattern, $candidate)) {
                    return $fake;
                }
            }
        }

        $described = FakeMedia::read($path) ?? FakeMedia::realImage($path);

        if ($described instanceof FakeMedia || ! $this->preventStrayMedia) {
            return $described ?? FakeMedia::guess($path);
        }

        ['disk' => $disk, 'path' => $label] = $media instanceof Media
            ? $this->input($media)
            : ['disk' => null, 'path' => $path];

        throw new RuntimeException($disk === null
            ? "Attempted to read [{$label}] without a matching fake input."
            : "Attempted to read [{$label}] on the [{$disk}] disk without a matching fake input.");
    }

    /**
     * Get the paths, URLs and filenames the patterns match the given media against.
     *
     * @return list<string>
     */
    protected function candidates(Media $media): array
    {
        $source = $media->source();

        return match (true) {
            is_string($source) => [$source],
            $source instanceof UploadedFile => [$source->getClientOriginalName(), $source->getPathname()],
            $source instanceof File => [$source->getPathname()],
            $source instanceof UrlInput => [$source->url()],
            default => [],
        };
    }

    /**
     * Answer the given FFmpeg or FFprobe command instead of running it.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     *
     * @internal
     */
    public function process(
        array $command,
        string $directory,
        string $phase,
        ?Workspace $workspace,
        array $destinations = [],
    ): array {
        return new FakeProcess($this, $command, $directory, $phase, $workspace, $destinations)->run();
    }

    /**
     * Record an export the application saved.
     *
     * @internal
     */
    public function recordSaved(Exportable $builder, ?string $path, Result $result): void
    {
        // A parallel HLS export encodes its parts under a private prefix before the finalizer
        // merges them, so we will record the merged presentation the application asked for.
        if (str_starts_with((string) $path, 'laravel-ffmpeg/queued/')) {
            return;
        }

        $this->saved[] = $this->record($builder, $path, ['result' => $result]);
    }

    /**
     * Replace the recorded result of an export with the result its builder returns to the application.
     *
     * Builders such as HLS exports and waveform peaks wrap the result of their export in their own.
     *
     * @internal
     */
    public function recordResult(Result $export, Result $result): void
    {
        foreach ($this->saved as $index => $record) {
            if ($record->result === $export) {
                $this->saved[$index] = $record->withResult($result);
            }
        }
    }

    /**
     * Record an export the application queued.
     *
     * @internal
     */
    public function recordQueued(Exportable $builder, ?string $path, array $queue): void
    {
        if ($queue['parallel'] && $path !== null) {
            $this->parallel[$queue['id']] = $path;
        }

        $this->queued[] = $this->record($builder, $path, $queue + ['queued' => true]);
    }

    /**
     * Record a merged HLS presentation, such as the master playlist of a parallel HLS export.
     *
     * @internal
     */
    public function recordMerge(PendingHlsMerge $merge, string $path, ?string $disk, HlsExportResult $result): void
    {
        $this->saved[] = new RecordedExport(
            $merge,
            $disk ?? config('filesystems.default'),
            $path,
            $this->paths([$path], $result),
            [],
            [],
            result: $result,
        );
    }

    /**
     * Record a live HLS session that ended, whether it completed, was cancelled or timed out.
     *
     * @internal
     */
    public function recordLive(
        PendingLiveHls $live,
        ?string $disk,
        Media|LiveHlsSource $source,
        LiveHlsResult $result,
    ): void {
        $this->saved[] = new RecordedExport(
            $live,
            $disk ?? config('filesystems.default'),
            $result->playlist,
            [$result->playlist, ...$result->segments],
            [$source instanceof Media ? $this->input($source) : ['disk' => null, 'path' => $source->url()]],
            [],
            result: $result,
        );
    }

    /**
     * Create the record of the given export.
     */
    protected function record(Exportable $builder, ?string $path, array $details): RecordedExport
    {
        ['inputs' => $inputs, 'destinations' => $destinations, 'command' => $command] = $builder->describe($path);
        $destination = array_find($destinations, fn (array $destination): bool => $destination['path'] === $path)
            ?? $destinations[0];

        return new RecordedExport(
            builder: $builder,
            disk: $destination['disk'],
            path: $destination['path'],
            paths: $this->paths(array_column($destinations, 'path'), $details['result'] ?? null),
            inputs: array_map($this->input(...), $inputs),
            command: $command,
            queued: $details['queued'] ?? false,
            connection: $details['connection'] ?? null,
            queue: $details['queue'] ?? null,
            parallel: $details['parallel'] ?? false,
            result: $details['result'] ?? null,
            variants: match (true) {
                $builder instanceof PendingHlsExport => $builder->variantNames(),
                $builder instanceof PendingDashExport => $builder->representationNames(),
                default => [],
            },
        );
    }

    /**
     * Get the destinations and the published files of an export, without duplicates.
     *
     * @return list<string>
     */
    protected function paths(array $destinations, ?Result $result): array
    {
        return collect($destinations)
            ->merge($result?->files()->pluck('path') ?? [])
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Describe the disk and path, URL, or filename an input reads.
     *
     * @return array{disk: string|null, path: string}
     */
    protected function input(Media $media): array
    {
        $source = $media->source();
        $disk = $media->disk();

        return match (true) {
            is_string($source) => ['disk' => is_string($disk) ? $disk : null, 'path' => $source],
            $source instanceof UploadedFile => ['disk' => null, 'path' => $source->getClientOriginalName()],
            $source instanceof File => ['disk' => null, 'path' => $source->getPathname()],
            $source instanceof UrlInput => ['disk' => null, 'path' => $source->url()],
            $source instanceof StillInput, $source instanceof PreparedImageInput => $this->input($source->image()),
            default => ['disk' => null, 'path' => $source->label()],
        };
    }

    /**
     * Get the exports that were saved, optionally only those matching the given path, properties or callback.
     *
     * @return Collection<int, RecordedExport>
     */
    public function saved(string|array|Closure|null $export = null): Collection
    {
        return $this->matching($this->saved, $export);
    }

    /**
     * Get the exports that were queued, optionally only those matching the given path, properties or callback.
     *
     * @return Collection<int, RecordedExport>
     */
    public function queued(string|array|Closure|null $export = null): Collection
    {
        return $this->matching($this->queued, $export);
    }

    /**
     * Get the records that match the given path pattern, properties, or callback.
     *
     * @param  list<RecordedExport>  $records
     * @return Collection<int, RecordedExport>
     */
    protected function matching(array $records, string|array|Closure|null $export): Collection
    {
        $callback = match (true) {
            $export === null => fn (): bool => true,
            is_string($export) => fn (RecordedExport $record): bool => array_any(
                $record->paths,
                fn (string $path): bool => Str::is($export, $path),
            ),
            default => $this->resolveTruthTest($export),
        };

        return collect($records)->filter(fn (RecordedExport $record): bool => (bool) $callback($record))->values();
    }

    /**
     * Assert an export matching the given path, properties or callback was saved.
     */
    public function assertSaved(string|array|Closure $export): void
    {
        $message = 'The expected export was not saved.'.$this->listing('Saved', $this->saved);

        if ($this->queued($export)->isNotEmpty()) {
            $message .= ' Did you mean to use assertQueued() instead?';
        }

        PHPUnit::assertTrue($this->saved($export)->isNotEmpty(), $message);
    }

    /**
     * Assert an export matching the given path, properties or callback was saved the given number of times.
     */
    public function assertSavedTimes(string|array|Closure $export, int $times = 1): void
    {
        $count = $this->saved($export)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            "The expected export was saved {$count} times instead of {$times} times.",
        );
    }

    /**
     * Assert no export matching the given path, properties or callback was saved.
     */
    public function assertNotSaved(string|array|Closure $export): void
    {
        PHPUnit::assertCount(0, $this->saved($export), 'The unexpected export was saved.');
    }

    /**
     * Assert no exports were saved.
     */
    public function assertNothingSaved(): void
    {
        PHPUnit::assertEmpty($this->saved, 'Exports were saved unexpectedly.'.$this->listing('Saved', $this->saved));
    }

    /**
     * Assert an export matching the given path, properties or callback was queued.
     */
    public function assertQueued(string|array|Closure $export): void
    {
        $message = 'The expected export was not queued.'.$this->listing('Queued', $this->queued);

        if ($this->saved($export)->isNotEmpty()) {
            $message .= ' Did you mean to use assertSaved() instead?';
        }

        PHPUnit::assertTrue($this->queued($export)->isNotEmpty(), $message);
    }

    /**
     * Assert an export matching the given path, properties or callback was queued the given number of times.
     */
    public function assertQueuedTimes(string|array|Closure $export, int $times = 1): void
    {
        $count = $this->queued($export)->count();

        PHPUnit::assertSame(
            $times,
            $count,
            "The expected export was queued {$count} times instead of {$times} times.",
        );
    }

    /**
     * Assert no export matching the given path, properties or callback was queued.
     */
    public function assertNotQueued(string|array|Closure $export): void
    {
        PHPUnit::assertCount(0, $this->queued($export), 'The unexpected export was queued.');
    }

    /**
     * Assert no exports were queued.
     */
    public function assertNothingQueued(): void
    {
        PHPUnit::assertEmpty(
            $this->queued,
            'Exports were queued unexpectedly.'.$this->listing('Queued', $this->queued),
        );
    }

    /**
     * Get a sentence that lists the paths of the given records.
     *
     * @param  list<RecordedExport>  $records
     */
    protected function listing(string $verb, array $records): string
    {
        if ($records === []) {
            return " {$verb}: none.";
        }

        $paths = collect($records)
            ->map(fn (RecordedExport $record): string => "[{$record->path}]")
            ->implode(', ');

        return " {$verb}: {$paths}.";
    }

    /**
     * Forward the opener methods, such as open() and disk(), to the media opener factory.
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->factory, $method, $parameters);
    }
}

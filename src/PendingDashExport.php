<?php

namespace ProtoneMedia\LaravelFFMpeg;

use DOMDocument;
use DOMElement;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Execution\CommandCompiler;
use ProtoneMedia\LaravelFFMpeg\Execution\Workspace;
use ProtoneMedia\LaravelFFMpeg\Pipeline\Exportable;
use ProtoneMedia\LaravelFFMpeg\Pipeline\MeasuresDuration;
use ProtoneMedia\LaravelFFMpeg\Pipeline\PackagesArtifacts;
use ProtoneMedia\LaravelFFMpeg\Pipeline\ShapesCommand;
use ProtoneMedia\LaravelFFMpeg\Pipeline\ShapesOutputs;
use ProtoneMedia\LaravelFFMpeg\Pipeline\ValidatesSelections;
use ProtoneMedia\LaravelFFMpeg\Pipeline\WritesManifest;
use ProtoneMedia\LaravelFFMpeg\Testing\FFMpegFake;

/**
 * A finite, unencrypted DASH export of H.264 and AAC in fragmented MP4.
 *
 * This builder makes no claims about live streaming or DRM.
 */
class PendingDashExport implements Exportable, MeasuresDuration, PackagesArtifacts, ShapesCommand, ShapesOutputs, ValidatesSelections, WritesManifest
{
    use Concerns\Clips;
    use Concerns\Fades;
    use Concerns\GlobalOptions;
    use Concerns\Metadata;
    use Concerns\OutputOptions;
    use Concerns\ResourceFilters;
    use Concerns\Resources;
    use Concerns\RunsExport;
    use Concerns\VideoFilters;
    use Conditionable, Macroable;

    /**
     * The export pipeline this builder configures.
     */
    protected readonly PendingExport $export;

    /**
     * The adaptation sets, keyed by name.
     *
     * Each set holds its type and the names of its representations.
     */
    protected array $sets = [];

    /**
     * The representations, keyed by name.
     */
    protected array $representations = [];

    /**
     * The destination paths each representation owns, collected during the save.
     */
    protected array $representationFiles = [];

    /**
     * Indicates if clear HLS playlists should share the DASH media files.
     */
    protected bool $sharedHls = false;

    /**
     * Create a new pending DASH export instance.
     */
    public function __construct(Media $media, string|Filesystem $disk, protected readonly float $segmentDuration)
    {
        if (! is_finite($segmentDuration) || $segmentDuration < 0.001 || $segmentDuration > 86400) {
            throw new InvalidArgumentException(
                'The DASH segment duration must be between 0.001 and 86400 seconds.'
            );
        }

        $this->export = new PendingExport($media, $disk, $this, 'dash-manifest');

        $this->export->defaultVideoEncoder('libx264')->audio('aac');
    }

    /**
     * Add an input and get its stable FFmpeg input index for representation maps.
     */
    public function addInput(Media $media): int
    {
        return $this->export->addInput($media);
    }

    /**
     * Set the video codec and its rate control.
     */
    public function video(
        ?string $codec = null,
        mixed $bitrate = null,
        ?float $crf = null,
        ?string $preset = null,
    ): static {
        $this->export->video($codec, $bitrate, $crf, $preset);

        return $this;
    }

    /**
     * Set additional video encoder options.
     */
    public function videoOptions(array $tokens): static
    {
        $this->export->videoOptions($tokens);

        return $this;
    }

    /**
     * Set the signaled color characteristics without transforming the pixel values.
     */
    public function color(string $primaries, string $transfer, string $space, string $range = 'tv'): static
    {
        $this->export->color($primaries, $transfer, $space, $range);

        return $this;
    }

    /**
     * Set the audio codec, bitrate and number of channels.
     */
    public function audio(?string $codec = null, mixed $bitrate = null, ?int $channels = null): static
    {
        $this->export->audio($codec, $bitrate, $channels);

        return $this;
    }

    /**
     * Set additional audio encoder options.
     */
    public function audioOptions(array $tokens): static
    {
        $this->export->audioOptions($tokens);

        return $this;
    }

    /**
     * Add an audio filter expression.
     */
    public function audioFilter(string $expression): static
    {
        $this->export->audioFilter($expression);

        return $this;
    }

    /**
     * Set the linear amplitude multiplier of the audio.
     *
     * A multiplier of zero mutes the audio.
     */
    public function volume(float $multiplier): static
    {
        $this->export->volume($multiplier);

        return $this;
    }

    /**
     * Map the streams that match the given FFmpeg specifier.
     */
    public function map(string $specifier): static
    {
        $this->export->map($specifier);

        return $this;
    }

    /**
     * Map a video stream.
     */
    public function mapVideo(
        Stream|int|null $stream = null,
        ?int $input = null,
        ?int $track = null,
        bool $optional = false,
    ): static {
        $this->export->mapVideo($stream, $input, $track, $optional);

        return $this;
    }

    /**
     * Map an audio stream.
     */
    public function mapAudio(
        Stream|int|null $stream = null,
        ?int $input = null,
        ?int $track = null,
        ?string $language = null,
        bool $optional = false,
    ): static {
        $this->export->mapAudio($stream, $input, $track, $language, $optional);

        return $this;
    }

    /**
     * Define an adaptation set of the given type.
     */
    public function adaptationSet(string $name, string $type): static
    {
        $this->export->assertOutputMutable();
        $this->identifier($name);

        if (isset($this->sets[$name])) {
            throw new InvalidArgumentException("The DASH adaptation set [{$name}] is already defined.");
        }

        if (! in_array($type, ['video', 'audio'], true)) {
            throw new InvalidArgumentException("The DASH adaptation set type [{$type}] must be video or audio.");
        }

        $this->sets[$name] = ['type' => $type, 'representations' => []];

        return $this;
    }

    /**
     * Define a representation within the given adaptation set.
     *
     * @param  callable(DashRepresentation): mixed  $configure
     */
    public function representation(string $name, string $adaptationSet, callable $configure): static
    {
        $this->export->assertOutputMutable();
        $this->identifier($name);

        if (isset($this->representations[$name])) {
            throw new InvalidArgumentException("The DASH representation [{$name}] is already defined.");
        }

        if (! isset($this->sets[$adaptationSet])) {
            throw new InvalidArgumentException("The DASH adaptation set [{$adaptationSet}] is not defined.");
        }

        if (count($this->representations) >= 64) {
            throw new InvalidArgumentException('A DASH export supports at most 64 representations.');
        }

        $representation = new DashRepresentation;

        $configure($representation);

        $this->representations[$name] = $representation;
        $this->sets[$adaptationSet]['representations'][] = $name;

        return $this;
    }

    /**
     * Write clear HLS VOD playlists that reference the same initialization and media files.
     */
    public function sharedHls(bool $enabled = true): static
    {
        $this->export->assertOutputMutable();

        $this->sharedHls = $enabled;

        return $this;
    }

    /**
     * Get the name of every representation, in output order.
     *
     * @internal
     */
    public function representationNames(): array
    {
        return array_map(strval(...), array_keys($this->representations));
    }

    /**
     * Ensure the given name is a simple path component.
     */
    protected function identifier(string $name): void
    {
        if (! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $name)) {
            throw new InvalidArgumentException('DASH names must be simple path components of at most 64 characters.');
        }
    }

    /**
     * Get the stream type of the given representation.
     */
    protected function type(string $name): string
    {
        foreach ($this->sets as $set) {
            if (in_array($name, $set['representations'], true)) {
                return $set['type'];
            }
        }

        throw new InvalidArgumentException('Undefined DASH representation.');
    }

    /**
     * Get one output per representation followed by the manifest output.
     *
     * @internal
     */
    public function outputs(array $default, ?string $path): array
    {
        $this->ensureExportable();

        $manifest = new ExportOutput($path ?? 'manifest.mpd', $this->export->filesystem());
        $destination = $manifest->destination()['path'];

        if (strtolower(pathinfo($destination, PATHINFO_EXTENSION)) !== 'mpd') {
            throw new InvalidArgumentException('A DASH manifest destination must have an mpd extension.');
        }

        $prefix = dirname($destination) === '.' ? '' : dirname($destination).'/';
        $outputs = [];
        $encoders = [];
        $clip = null;

        foreach ($this->representations as $name => $representation) {
            $settings = $representation->inherit($this->export->outputConfiguration());
            $type = $this->type($name);

            $this->ensureRepresentationIsEncodable($name, $type, $settings);

            // Players switch between the representations of one set without reinitializing
            // their decoder, so a set cannot mix H.264 and VP9.
            $set = $this->adaptationSetOf($name);
            $encoders[$set] ??= $settings[$type]['codec'];

            if ($encoders[$set] !== $settings[$type]['codec']) {
                throw new InvalidArgumentException(
                    "The representations of the DASH adaptation set [{$set}] must use one encoder."
                );
            }

            if ($outputs !== [] && $settings['clip'] !== $clip) {
                throw new InvalidArgumentException('DASH representations require identical clips.');
            }

            $clip = $settings['clip'];

            $this->ensureDashOwnsAlignment($type, $settings);

            $outputs[] = new ExportOutput("{$prefix}{$name}/index.mpd", $this->export->filesystem())
                ->configure($this->onlyRepresentationType($type, $settings));
        }

        $outputs[] = $manifest->configure($this->export->outputConfiguration());

        return $outputs;
    }

    /**
     * Ensure every adaptation set has representations and the DOM extension is available.
     */
    protected function ensureExportable(): void
    {
        if ($this->representations === []) {
            throw new InvalidArgumentException('A DASH export requires at least one representation.');
        }

        foreach ($this->sets as $name => $set) {
            if ($set['representations'] === []) {
                throw new InvalidArgumentException("The DASH adaptation set [{$name}] has no representations.");
            }
        }

        if (! class_exists(DOMDocument::class)) {
            throw new InvalidArgumentException('DASH requires the PHP DOM XML extension.');
        }
    }

    /**
     * Ensure the given representation encodes one mapped stream of its type with an accurate clip.
     */
    protected function ensureRepresentationIsEncodable(int|string $name, string $type, array $settings): void
    {
        if ($settings['maps'] === []) {
            throw new InvalidArgumentException("The DASH representation [{$name}] requires an explicit map.");
        }

        if ($settings['omitAudio'] || $settings['omitVideo']) {
            throw new InvalidArgumentException("The DASH representation [{$name}] cannot omit streams.");
        }

        if ($settings['videoStreams'] !== [] || ($settings['audioStreams'] ?? []) !== []) {
            throw new InvalidArgumentException(
                "The DASH representation [{$name}] cannot override per-track settings."
            );
        }

        $codecs = $type === 'video' ? ['libx264', 'libvpx-vp9'] : ['aac'];

        if (! in_array($settings[$type]['codec'] ?? null, $codecs, true)) {
            throw new InvalidArgumentException(
                "The DASH representation [{$name}] must encode {$type} with [".implode('] or [', $codecs).'].'
            );
        }

        if (($settings['clip']['seek'] ?? 'accurate') !== 'accurate') {
            throw new InvalidArgumentException("The DASH representation [{$name}] requires an accurate clip.");
        }
    }

    /**
     * Ensure the representation settings leave the muxer, codecs and segment alignment to DASH.
     */
    protected function ensureDashOwnsAlignment(string $type, array $settings): void
    {
        if ($type === 'video' && Arr::hasAny(
            $settings['video'],
            ['g', 'keyint_min', 'sc_threshold', 'x264-params', 'x265-params'],
        )) {
            throw new InvalidArgumentException('DASH owns video encoder GOP and segment alignment settings.');
        }

        foreach ($settings['outputOptions'] as $token) {
            if ($token === '-f'
                || preg_match('/\A-(?:c|r|fpsmax|g|keyint_min|sc_threshold|x264-params|x265-params)(?::|\z)/', $token)) {
                throw new InvalidArgumentException(
                    'DASH owns its muxer, stream codecs, frame rate, and segment alignment.'
                );
            }
        }
    }

    /**
     * Remove the settings of the stream type the representation does not carry.
     */
    protected function onlyRepresentationType(string $type, array $settings): array
    {
        $settings[$type === 'video' ? 'audio' : 'video'] = [];
        $settings[$type === 'video' ? 'audioStreams' : 'videoStreams'] = [];
        $settings[$type === 'video' ? 'audioFilters' : 'videoFilters'] = [];

        return $settings;
    }

    /**
     * Get the command with the DASH muxer options in front of each representation output.
     *
     * @internal
     */
    public function command(array $default, array $outputs, array $paths, ?array $outputPaths): array
    {
        $result = [];
        $targets = $outputPaths
            ?? array_map(fn (int|string $index): string => "[output:{$index}]", array_keys($outputs));

        foreach ($default as $token) {
            $index = array_search($token, $targets, true);

            if ($index !== false) {
                if ($this->type(array_keys($this->representations)[$index]) === 'video') {
                    $result[] = '-force_key_frames:v';
                    $result[] = 'expr:gte(t,n_forced*'.CommandCompiler::timestamp($this->segmentDuration).')';

                    // The closed GOP flag and scene cut threshold are x264 settings that libvpx
                    // does not use, so FFmpeg would warn about them for VP9 representations.
                    if ($outputs[$index]->outputConfiguration()['video']['codec'] === 'libx264') {
                        $result[] = '-flags:v';
                        $result[] = '+cgop';
                        $result[] = '-sc_threshold:v';
                        $result[] = '0';
                    }
                }

                // FFmpeg writes VP9 to WebM segments by default, while the init.mp4 and .m4s
                // names and the shared HLS playlists require fragmented MP4.
                $result[] = '-f';
                $result[] = 'dash';
                $result[] = '-dash_segment_type';
                $result[] = 'mp4';
                $result[] = '-seg_duration';
                $result[] = CommandCompiler::timestamp($this->segmentDuration);
                $result[] = '-use_template';
                $result[] = '1';
                $result[] = '-use_timeline';
                $result[] = '1';
                $result[] = '-window_size';
                $result[] = '0';
                $result[] = '-extra_window_size';
                $result[] = '0';
                $result[] = '-init_seg_name';
                $result[] = 'init.mp4';
                $result[] = '-media_seg_name';
                $result[] = 'segment-$Number%08d$.m4s';
            }

            $result[] = $token;
        }

        return $result;
    }

    /**
     * Ensure each representation maps exactly one stream of its declared type.
     *
     * @internal
     */
    public function selections(array $expected): void
    {
        foreach (array_keys($this->representations) as $index => $name) {
            if ($expected[$index] !== [$this->type($name)]) {
                throw MediaException::probing(
                    'A DASH representation must map exactly one stream of its declared type.',
                    'mapping',
                );
            }
        }
    }

    /**
     * Ensure the duration is known and keeps the segment inventory within its limit.
     *
     * @internal
     */
    public function duration(array $metadata, ?float $default): float
    {
        if ($default === null || $default <= 0) {
            throw new InvalidArgumentException('DASH requires a known positive presentation duration.');
        }

        if (ceil($default / $this->segmentDuration) * count($this->representations) > DashManifest::LIMIT) {
            throw new InvalidArgumentException('The DASH segment inventory must stay within 100000 segments.');
        }

        return $default;
    }

    /**
     * Get a private directory per representation followed by the manifest path.
     *
     * @internal
     */
    public function outputPaths(array $default, array $outputs, Workspace $workspace): array
    {
        $paths = [];

        foreach (array_keys($this->representations) as $name) {
            $directory = "{$workspace->path}/dash-{$name}";

            if (! mkdir($directory, 0700)) {
                throw MediaException::encoding('Cannot create the private DASH workspace.', 'filesystem');
            }

            $paths[] = "{$directory}/index.mpd";
        }

        $paths[] = "{$workspace->path}/manifest.mpd";

        return $paths;
    }

    /**
     * Run the export and publish the manifest and its representations.
     */
    public function save(?string $path = null): DashExportResult
    {
        $this->export->assertOutputMutable();

        if ($path === null) {
            throw new InvalidArgumentException('DASH requires a manifest destination.');
        }

        $this->outputs([], $path);
        $this->export->inspect();

        foreach ($this->representations as $representation) {
            $representation->freeze();
        }

        $this->representationFiles = [];
        $result = $this->export->save($path);

        $presentation = new DashExportResult(
            $result->files()->all(),
            $result->processes()->all(),
            $this->representationFiles,
            $this->sets,
        );

        FFMpegFake::active()?->recordResult($result, $presentation);

        return $presentation;
    }

    /**
     * Combine the representation manifests into one and get every artifact to publish.
     *
     * @internal
     */
    public function artifacts(array $default, array $outputs, array $paths): array
    {
        [$document, $root, $sets] = $this->createManifest();
        $segments = [];
        $playlists = [];
        $info = [];
        $clocks = [];
        $total = 0;
        $longest = 0;

        foreach (array_keys($this->representations) as $index => $name) {
            $parsed = $this->readRepresentation($index, $name, $outputs[$index], $paths[$index]);
            $total += count($parsed['durations']);

            if ($total > DashManifest::LIMIT) {
                DashManifest::fail();
            }

            // Each adaptation set declares segment alignment, so all of its representations
            // must share one segment clock or players could not switch between them.
            $setName = $this->adaptationSetOf($name);

            $this->ensureClocksAlign($clocks[$setName] ?? null, $parsed['durations']);

            $clocks[$setName] = $parsed['durations'];
            $longest = max($longest, array_sum($parsed['durations']));
            $representation = $this->importRepresentation($document, $parsed['representation'], $name);

            $sets[$setName]->appendChild($representation);

            [$files, $peak, $bytes] = $this->representationArtifacts($parsed);

            array_push($segments, ...$files);

            $info[$name] = $this->representationInfo($parsed, $representation, $peak, $bytes);

            if ($this->sharedHls) {
                $playlists[] = $this->writeRepresentationPlaylist($parsed);
            }
        }

        $this->setManifestDurations($root, $longest, $clocks);

        $master = array_key_last($outputs);

        if ($this->sharedHls) {
            $playlists[] = $this->writeSharedHlsMaster($info, $master, $outputs[$master], $paths[$master]);
        }

        $this->write($paths[$master], $document->saveXML());

        $artifacts = [...$segments, ...$playlists, ['path' => $paths[$master], 'output' => $master,
            'role' => 'dash-manifest', 'destination' => $outputs[$master]->destination()]];

        $this->ensureArtifactDestinationsAreValid($artifacts);

        return $artifacts;
    }

    /**
     * Set the presentation length and the longest segment on the manifest root.
     */
    protected function setManifestDurations(DOMElement $root, float $longest, array $clocks): void
    {
        $root->setAttribute('mediaPresentationDuration', 'PT'.CommandCompiler::timestamp($longest).'S');
        $root->setAttribute(
            'maxSegmentDuration',
            'PT'.CommandCompiler::timestamp(max(array_map(max(...), $clocks))).'S',
        );
    }

    /**
     * Read the manifest FFmpeg wrote for the given representation.
     */
    protected function readRepresentation(int $index, int|string $name, ExportOutput $output, string $path): array
    {
        return [
            'index' => $index,
            'name' => $name,
            'output' => $output,
            'path' => $path,
            ...DashManifest::read($path, $this->type($name)),
        ];
    }

    /**
     * Get the name of the adaptation set that holds the given representation.
     */
    protected function adaptationSetOf(int|string $name): int|string
    {
        return array_find_key(
            $this->sets,
            fn ($set): bool => in_array($name, $set['representations'], true),
        );
    }

    /**
     * Get the attributes a shared HLS master playlist needs for the given representation.
     */
    protected function representationInfo(array $parsed, DOMElement $representation, int $peak, int $bytes): array
    {
        return [
            'type' => $this->type($parsed['name']),
            'bandwidth' => $peak,
            'average' => (int) ceil(8 * $bytes / array_sum($parsed['durations'])),
            'codecs' => $representation->getAttribute('codecs'),
            'width' => $representation->getAttribute('width'),
            'height' => $representation->getAttribute('height'),
        ];
    }

    /**
     * Ensure the destinations of the given artifacts are valid on the export filesystem.
     */
    protected function ensureArtifactDestinationsAreValid(array $artifacts): void
    {
        $this->export->validateDestinations(array_map(
            fn (array $artifact): ExportOutput => new ExportOutput(
                $artifact['destination']['path'],
                $this->export->filesystem(),
            ),
            $artifacts,
        ));
    }

    /**
     * Create the static manifest document with an empty node for each adaptation set.
     *
     * @return array{0: DOMDocument, 1: DOMElement, 2: array<int|string, DOMElement>}
     */
    protected function createManifest(): array
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS(DashManifest::NS, 'MPD');

        $document->appendChild($root);
        $root->setAttribute('type', 'static');
        $root->setAttribute('profiles', 'urn:mpeg:dash:profile:isoff-live:2011');
        $root->setAttribute('minBufferTime', 'PT'.CommandCompiler::timestamp($this->segmentDuration * 2).'S');

        $period = $root->appendChild($document->createElementNS(DashManifest::NS, 'Period'));

        $period->setAttribute('start', 'PT0S');

        $sets = [];

        foreach ($this->sets as $name => $set) {
            $node = $period->appendChild($document->createElementNS(DashManifest::NS, 'AdaptationSet'));

            $node->setAttribute('id', (string) count($sets));
            $node->setAttribute('contentType', $set['type']);
            $node->setAttribute('segmentAlignment', 'true');
            $node->setAttribute('startWithSAP', '1');

            $sets[$name] = $node;
        }

        return [$document, $root, $sets];
    }

    /**
     * Ensure the segment durations match those of the adaptation set's earlier representations.
     *
     * @param  list<float>|null  $clock
     * @param  list<float>  $durations
     */
    protected function ensureClocksAlign(?array $clock, array $durations): void
    {
        if ($clock === null) {
            return;
        }

        if (count($clock) !== count($durations)) {
            DashManifest::fail();
        }

        foreach ($durations as $index => $duration) {
            if (abs($duration - $clock[$index]) > 0.000001) {
                DashManifest::fail();
            }
        }
    }

    /**
     * Import the parsed representation and point its segment template at the representation's files.
     */
    protected function importRepresentation(DOMDocument $document, DOMElement $parsed, int|string $name): DOMElement
    {
        $representation = $document->importNode($parsed, true);

        if (! $representation instanceof DOMElement) {
            DashManifest::fail();
        }

        $representation->setAttribute('id', $name);

        $template = $representation->getElementsByTagNameNS(DashManifest::NS, 'SegmentTemplate')->item(0);

        if (! $template instanceof DOMElement) {
            DashManifest::fail();
        }

        $template->setAttribute('initialization', "{$name}/init.mp4");
        $template->setAttribute('media', $name.'/segment-$Number%08d$.m4s');

        return $representation;
    }

    /**
     * Validate the representation's files and return their artifacts, peak bitrate and media bytes.
     *
     * The parsed manifest also holds the representation's output index, name, output and local manifest path.
     *
     * @param  array<string, mixed>  $parsed
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int}
     */
    protected function representationArtifacts(array $parsed): array
    {
        ['index' => $index, 'name' => $name, 'output' => $output, 'path' => $path] = $parsed;
        $destination = $output->destination();
        $prefix = dirname($destination['path']).'/';
        $artifacts = [];
        $peak = 0;
        $bytes = 0;

        foreach ($parsed['files'] as $fileIndex => $filename) {
            $local = dirname($path)."/{$filename}";

            if ($fileIndex > 0) {
                $size = $this->export->validateArtifact($local, 'dash-segment');
                $bytes += $size;
                $peak = max($peak, (int) ceil(8 * $size / $parsed['durations'][$fileIndex - 1]));
            }

            $target = $destination;
            $target['path'] = "{$prefix}{$filename}";
            $this->representationFiles[$name][$target['path']] = true;
            $artifact = [
                'path' => $local,
                'output' => $index,
                'role' => $fileIndex === 0 ? 'dash-init' : 'dash-segment',
                'destination' => $target,
            ];

            if ($fileIndex === 1) {
                $directory = dirname($path);
                $artifact += [
                    'probe' => true,
                    'probePath' => PendingExport::fragmentProbe(
                        "{$directory}/init.mp4",
                        $local,
                        "{$directory}/probe.mp4",
                    ),
                ];
            }

            $artifacts[] = $artifact;
        }

        return [$artifacts, $peak, $bytes];
    }

    /**
     * Write the clear HLS playlist that references the representation's DASH files.
     *
     * The parsed manifest also holds the representation's output index, name, output and local manifest path.
     *
     * @param  array<string, mixed>  $parsed
     */
    protected function writeRepresentationPlaylist(array $parsed): array
    {
        [
            'index' => $index,
            'name' => $name,
            'output' => $output,
            'path' => $path,
            'durations' => $durations,
        ] = $parsed;
        $lines = ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-TARGETDURATION:'.max(1, (int) ceil(max($durations))),
            '#EXT-X-MEDIA-SEQUENCE:1', '#EXT-X-PLAYLIST-TYPE:VOD', '#EXT-X-MAP:URI="init.mp4"'];

        foreach ($durations as $position => $duration) {
            $lines[] = '#EXTINF:'.sprintf('%.9f', $duration).',';
            $lines[] = sprintf('segment-%08d.m4s', $position + 1);
        }

        $lines[] = '#EXT-X-ENDLIST';
        $local = dirname($path).'/index.m3u8';

        $this->write($local, implode("\n", $lines)."\n");

        $destination = $output->destination();
        $destination['path'] = dirname($destination['path']).'/index.m3u8';
        $this->representationFiles[$name][$destination['path']] = true;

        return ['path' => $local, 'output' => $index, 'role' => 'hls-playlist', 'destination' => $destination];
    }

    /**
     * Write the clear HLS master playlist next to the DASH manifest.
     *
     * @param  array<int|string, array<string, mixed>>  $info
     */
    protected function writeSharedHlsMaster(array $info, int $master, ExportOutput $output, string $path): array
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:7'];
        $audio = collect($info)->filter(fn (array $item): bool => $item['type'] === 'audio');

        foreach ($audio as $name => $item) {
            $lines[] = "#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID=\"audio\",NAME=\"{$name}\""
                .',DEFAULT='.($audio->keys()->first() === $name ? 'YES' : 'NO')
                .",AUTOSELECT=YES,URI=\"{$name}/index.m3u8\"";
        }

        foreach ($info as $name => $item) {
            if ($item['type'] === 'audio' && count($info) !== $audio->count()) {
                continue;
            }

            $bandwidth = (int) $item['bandwidth']
                + ($item['type'] === 'video' && $audio->isNotEmpty() ? $audio->max('bandwidth') : 0);
            $average = $item['average']
                + ($item['type'] === 'video' && $audio->isNotEmpty() ? $audio->max('average') : 0);
            $codecs = array_unique([
                $item['codecs'],
                ...($item['type'] === 'video' ? $audio->pluck('codecs')->all() : []),
            ]);
            $video = '';

            if ($item['type'] === 'video') {
                $video = ",RESOLUTION={$item['width']}x{$item['height']}"
                    .($audio->isNotEmpty() ? ',AUDIO="audio"' : '');
            }

            $lines[] = "#EXT-X-STREAM-INF:BANDWIDTH={$bandwidth},AVERAGE-BANDWIDTH={$average}"
                .',CODECS="'.implode(',', $codecs).'"'.$video;
            $lines[] = "{$name}/index.m3u8";
        }

        $local = dirname($path).'/master.m3u8';

        $this->write($local, implode("\n", $lines)."\n");

        $destination = $output->destination();
        $destination['path'] = (dirname($destination['path']) === '.' ? '' : dirname($destination['path']).'/')
            .'master.m3u8';

        return ['path' => $local, 'output' => $master, 'role' => 'hls-master', 'destination' => $destination];
    }

    /**
     * Write a private manifest or playlist file within the 16 MiB limit.
     */
    protected function write(string $path, string $bytes): void
    {
        if (strlen($bytes) > Media::MAX_MANIFEST_BYTES
            || @file_put_contents($path, $bytes) !== strlen($bytes)
            || ! chmod($path, 0600)) {
            throw MediaException::validation(
                'Cannot finalize a DASH presentation within the 16 MiB manifest limit.',
                'artifact',
            );
        }
    }
}

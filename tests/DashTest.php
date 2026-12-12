<?php

namespace ProtoneMedia\LaravelFFMpeg\Tests;

use DOMDocument;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ProtoneMedia\LaravelFFMpeg\DashManifest;
use ProtoneMedia\LaravelFFMpeg\DashRepresentation;
use ProtoneMedia\LaravelFFMpeg\Events;
use ProtoneMedia\LaravelFFMpeg\Exceptions\ExportCancelled;
use ProtoneMedia\LaravelFFMpeg\Exceptions\MediaException;
use ProtoneMedia\LaravelFFMpeg\Http\HlsPresentation;
use ProtoneMedia\LaravelFFMpeg\Media;
use ProtoneMedia\LaravelFFMpeg\PendingDashExport;
use ProtoneMedia\LaravelFFMpeg\Progress;
use ProtoneMedia\LaravelFFMpeg\Queue\ExportPlan;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use ProtoneMedia\LaravelFFMpeg\Support\Hls;

class DashTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.local.root' => $this->root.'/disk']);
        Event::fake([Events\ExportStarting::class, Events\ExportCompleted::class, Events\ExportFailed::class,
            Events\ExportCancelled::class, Events\QueuedExportCompleted::class]);
    }

    protected function source(): Media
    {
        $ffmpeg = $this->useRealFFMpeg();
        $disk = Storage::disk('local');
        $disk->makeDirectory('');
        $process = Process::run(
            [
                $ffmpeg,
                '-v',
                'error',
                '-f',
                'lavfi',
                '-i',
                'testsrc2=size=160x96:rate=20:duration=2.3',
                '-f',
                'lavfi',
                '-i',
                'sine=frequency=440:sample_rate=48000:duration=2.3',
                '-map',
                '0:v',
                '-map',
                '1:a',
                '-c:v',
                'libx264',
                '-threads',
                '1',
                '-c:a',
                'aac',
                $disk->path('source.mkv'),
            ],
        );

        $this->assertProcessSucceeded($process);

        return FFMpeg::disk('local')->open('source.mkv');
    }

    protected function export(Media $media): PendingDashExport
    {
        return (new PendingDashExport($media, 'local', 0.7))
            ->adaptationSet('picture', 'video')
            ->adaptationSet('sound', 'audio')
            ->representation(
                'low',
                'picture',
                fn (DashRepresentation $r) => $r->map('0:v:0')->resize(width: 80)->video(bitrate: '120k'),
            )
            ->representation('high', 'picture', fn (DashRepresentation $r) => $r->map('0:v:0')->video(bitrate: '300k'))
            ->representation('audio', 'sound', fn (DashRepresentation $r) => $r->map('0:a:0')->audio(bitrate: '48k'))
            ->representation(
                'audio-high',
                'sound',
                fn (DashRepresentation $r) => $r->map('0:a:0')->audio(bitrate: '96k'),
            );
    }

    public function test_inspect_is_pure_and_queue_state_roundtrips_with_explicit_adaptation_sets(): void
    {
        Process::fake();
        $export = $this->export(FFMpeg::disk('absent')->open('unread.mp4'))
            ->sharedHls()
            ->outputOptions(['-threads', '2']);
        $command = $export->inspect();

        $this->assertSame($command, $export->inspect());
        $this->assertSame($command, unserialize(serialize(new ExportPlan($export)))->restore()->inspect());
        $this->assertSame(4, count(array_keys($command, 'dash', true)));
        $this->assertContains('expr:gte(t,n_forced*0.7)', $command);
        $this->assertContains('segment-$Number%08d$.m4s', $command);
        $this->assertFalse(is_callable([new DashRepresentation, 'toDisk']));
        $this->assertFalse(is_callable([new DashRepresentation, 'audioGroup']));
        Process::assertNothingRan();
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_native_mpd_and_opt_in_hls_decode_the_exact_same_owned_segments(): void
    {
        $media = $this->source();
        $storage = Storage::disk('memory');
        $storage->put('source.mkv', Storage::disk('local')->get('source.mkv'));
        $writes = $writeOptions = [];
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')
            ->andReturnUsing(function ($path, $stream, $options) use ($storage, &$writes, &$writeOptions) {
                $writes[] = $path;
                $writeOptions[serialize($options)] = $options;

                return $storage->put($path, $stream, $options);
            });
        $disk->shouldReceive('size')
            ->andReturnUsing(fn ($path) => $storage->size($path));
        $result = $this->export(FFMpeg::disk('memory')->open('source.mkv'))
            ->sharedHls()
            ->toDisk($disk, ['CacheControl' => 'max-age=60'])
            ->visibility('private')
            ->save('nested/é #?/manifest.mpd');

        $this->assertSame('nested/é #?/manifest.mpd', $result->manifest()->path);
        $this->assertSame('nested/é #?/master.m3u8', $result->hlsPlaylist()->path);
        $this->assertSame($result->manifest()->path, end($writes));
        $this->assertSame([['CacheControl' => 'max-age=60', 'visibility' => 'private']], array_values($writeOptions));
        $this->assertSame(1, $result->processes()->count());
        $this->assertSame([
            'dash-init' => 4,
            'dash-segment' => 16,
            'hls-playlist' => 4,
            'hls-master' => 1,
            'dash-manifest' => 1,
        ],
            $result->files()->countBy('role')->all());
        $this->assertCount(2, $result->adaptationSets());

        $xml = new DOMDocument;
        $xml->loadXML($storage->get($result->manifest()->path));

        $this->assertSame(4, $xml->getElementsByTagName('Representation')->length);

        $firstManifest = array_search('nested/é #?/low/index.m3u8', $writes);

        foreach (array_slice($writes, 0, $firstManifest) as $path) {
            $this->assertMatchesRegularExpression('/\.(?:mp4|m4s)\z/', $path);
        }

        $local = Storage::disk('local');

        foreach ($result->files() as $file) {
            $local->put($file->path, $storage->get($file->path));
            // FFmpeg interprets literal #/? in a local playlist path as URL syntax.
            $local->put('playback/'.substr($file->path, strlen('nested/é #?/')), $storage->get($file->path));
        }

        $videoTimelines = [];

        foreach ($xml->getElementsByTagName('Representation') as $representation) {
            $name = $representation->getAttribute('id');
            $files = $result->representation($name)
                ->files();
            $this->assertCount(6, $files);
            $template = $representation->getElementsByTagName('SegmentTemplate')
                ->item(0);
            $this->assertTrue($local->exists('nested/é #?/'.$template->getAttribute('initialization')));
            $playlist = $local->get('nested/é #?/'.$name.'/index.m3u8');
            preg_match_all('/^segment-[0-9]+\.m4s$/m', $playlist, $matches);
            $this->assertSame(
                $files->where('role', 'dash-segment')->map(fn ($file) => basename($file->path))->values()->all(),
                $matches[0],
            );

            foreach ($files->where('role', 'dash-segment')->values() as $i => $file) {
                $this->assertSame(
                    'nested/é #?/'.str_replace(
                        '$Number%08d$',
                        sprintf('%08d', $i + 1),
                        $template->getAttribute('media'),
                    ),
                    $file->path,
                );
                $probe = $this->root.'/workspaces/fragment.mp4';
                file_put_contents($probe, $local->get('nested/é #?/'.$name.'/init.mp4').$local->get($file->path));
                $check = Process::run(
                    [
                        config('laravel-ffmpeg.ffprobe.binaries'), '-v', 'error', '-show_streams', '-show_packets',
                        '-of', 'json', $probe,
                    ],
                );
                $this->assertProcessSucceeded($check);
                $data = json_decode($check->output(), true);
                $this->assertSame(
                    [str_starts_with($name, 'audio') ? 'audio' : 'video'],
                    array_column($data['streams'], 'codec_type'),
                );

                if (! str_starts_with($name, 'audio')) {
                    $this->assertStringContainsString('K', $data['packets'][0]['flags']);
                    $this->assertSame($name === 'low' ? 80 : 160, $data['streams'][0]['width']);
                }
            }

            if (! str_starts_with($name, 'audio')) {
                $videoTimelines[] = $xml->saveXML($template->getElementsByTagName('SegmentTimeline')->item(0));
            }

            $this->decode($local->path('playback/'.$name.'/index.m3u8'), ['-map', '0']);
        }

        $this->assertSame($videoTimelines[0], $videoTimelines[1]);

        $this->decode(
            $local->path('playback/manifest.mpd'),
            ['-map', '0:v:0', '-map', '0:v:1', '-map', '0:a:0', '-map', '0:a:1'],
        );
        $this->decode($local->path('playback/master.m3u8'), ['-map', '0:v:0', '-map', '0:a:0']);
        unlink($this->root.'/workspaces/fragment.mp4');

        $this->assertWorkspacesAreCleanedUp();
        Event::assertDispatched(Events\ExportCompleted::class);
    }

    protected function decode(string $path, array $maps): void
    {
        $binary = config('laravel-ffmpeg.ffmpeg.binaries');
        $decode = Process::run([$binary, '-v', 'error', '-xerror', '-i', $path, ...$maps, '-f', 'null', '-']);

        $this->assertProcessSucceeded($decode);
    }

    public function test_shared_hls_plays_through_protected_hls_routes(): void
    {
        $result = $this->export($this->source())
            ->sharedHls()
            ->save('protected/manifest.mpd');
        $disk = Storage::disk('local');
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        Hls::define('dash', resolve: fn () => $result->playback(), authorize: fn () => true);
        Hls::routes('/dash/hls', name: 'dash.hls', playback: 'dash');
        $this->actingAs(new GenericUser(['id' => 1]));
        $links = fn (string $text) => preg_match_all('~https?://[^\s"]+~', $text, $matches) ? $matches[0] : [];

        $master = $this->get(Hls::url('dash.hls', [], expires: now()->addMinutes(5)))
            ->assertOk()
            ->getContent();

        $this->assertSame(2, substr_count($master, '#EXT-X-STREAM-INF:'));
        $this->assertCount(4, $links($master));

        $variant = $this->get($links($master)[2])
            ->assertOk()
            ->getContent();
        $media = $links($variant);

        $this->assertCount(5, $media);

        $init = $result->representation('low')
            ->files()
            ->firstWhere('role', 'dash-init');

        $this->assertSame($disk->get($init->path), $this->get($media[0])->assertOk()->streamedContent());

        $selected = $result->playbackForVariants(['low'])
            ->render($result->playback()->file(), fn ($id) => 'owned/'.$id);

        $this->assertSame(1, substr_count($selected, '#EXT-X-STREAM-INF:'));
        $this->assertSame(2, substr_count($selected, '#EXT-X-MEDIA:'));
        $this->assertNotContains('dash-manifest', array_column($result->playback()->toArray()['files'], 'role'));
    }

    public function test_queued_jobs_do_not_generate_hls_by_default(): void
    {
        $export = $this->export($this->source());
        $job = unserialize(serialize($export->queued()->job('queued/manifest.mpd')));
        $job->handle();

        $this->assertTrue(Storage::disk('local')->exists('queued/manifest.mpd'));
        $this->assertFalse(Storage::disk('local')->exists('queued/master.m3u8'));

        $this->decode(Storage::disk('local')->path('queued/manifest.mpd'), ['-map', '0']);

        Event::assertDispatched(Events\QueuedExportCompleted::class, fn ($event) => $event->playback === null);
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_queued_jobs_generate_shared_hls_when_requested(): void
    {
        unserialize(
            serialize($this->export($this->source())->sharedHls()->queued()->job('shared/manifest.mpd')),
        )->handle();

        Event::assertDispatched(Events\QueuedExportCompleted::class, fn ($event) => $event->playback !== null
            && HlsPresentation::fromArray($event->playback)->file()['path'] === 'shared/master.m3u8');
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_cancellation_before_publication_publishes_nothing_and_preserves_events(): void
    {
        $export = $this->export($this->source())->onProgress(static function ($progress) {
            if ($progress->phase === Progress::VALIDATION) {
                throw new ExportCancelled;
            }
        });

        $this->assertThrows(fn () => $export->save('cancel/manifest.mpd'), ExportCancelled::class);
        $this->assertSame([], Storage::disk('local')->allFiles('cancel'));
        Event::assertDispatched(Events\ExportCancelled::class);
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_partial_publication_reports_exact_children_and_never_publishes_the_manifest(): void
    {
        $export = $this->export($this->source());
        $writes = [];
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')
            ->andReturnUsing(function ($path, $stream) use (&$writes) {
                if (count($writes) === 2) {
                    return false;
                }

                $writes[$path] = strlen(stream_get_contents($stream));

                return true;
            });
        $disk->shouldReceive('size')
            ->andReturnUsing(function ($path) use (&$writes) {
                return $writes[$path];
            });

        $this->assertThrows(function () use ($export, $disk) {
            $export->toDisk($disk)->save('partial/manifest.mpd');
        }, function (MediaException $exception) use (&$writes) {
            $this->assertSame(Progress::PUBLICATION, $exception->phase);
            $this->assertCount(2, $exception->published);
            $this->assertSame(array_keys($writes), array_column($exception->published, 'path'));
            $this->assertSame('partial/low/segment-00000002.m4s', $exception->destination['path']);

            return true;
        });
        Event::assertDispatched(Events\ExportFailed::class);
        $this->assertWorkspacesAreCleanedUp();
    }

    public function test_dash_keeps_owning_the_keyframe_interval(): void
    {
        Process::fake();

        $export = (new PendingDashExport(FFMpeg::disk('local')->open('unread.mp4'), 'local', 0.7))
            ->adaptationSet('picture', 'video')
            ->representation('fixed', 'picture', fn (DashRepresentation $r) => $r->map('0:v:0')->keyframeInterval(24));

        $this->assertThrows(
            fn () => $export->inspect(),
            InvalidArgumentException::class,
            'DASH owns video encoder GOP and segment alignment settings.',
        );
        Process::assertNothingRan();
    }

    public function test_wrong_stream_mapping_fails_before_encoding(): void
    {
        $export = (new PendingDashExport($this->source(), 'local', 1))
            ->adaptationSet('v', 'video')
            ->representation('wrong', 'v', fn ($r) => $r->map('0:a:0'));

        $this->assertThrows(fn () => $export->save('bad/manifest.mpd'), function (MediaException $exception) {
            $this->assertSame('mapping', $exception->category);

            return true;
        });
        $this->assertSame([], Storage::disk('local')->allFiles('bad'));
    }

    public static function streamTypes(): array
    {
        return [['video'], ['audio']];
    }

    #[DataProvider('streamTypes')]
    public function test_single_type_finite_clipped_dash_and_shared_hls_decode(string $type): void
    {
        $export = (new PendingDashExport($this->source(), 'local', 0.7))
            ->adaptationSet('only', $type)
            ->representation('stream', 'only', fn ($r) => $r->map($type === 'video' ? '0:v:0' : '0:a:0'))
            ->clip(0.3, 1.2)
            ->sharedHls();
        $result = $export->save('single/manifest.mpd');
        $this->decode(Storage::disk('local')->path($result->manifest()->path), ['-map', '0']);
        $this->decode(Storage::disk('local')->path($result->hlsPlaylist()->path), ['-map', '0']);

        $this->assertCount(2, $result->files()->where('role', 'dash-segment'));
    }

    public function test_vp9_representations_align_and_play_next_to_h264(): void
    {
        $result = (new PendingDashExport($this->source(), 'local', 0.7))
            ->adaptationSet('h264', 'video')
            ->adaptationSet('vp9', 'video')
            ->adaptationSet('sound', 'audio')
            ->representation('avc', 'h264', fn (DashRepresentation $r) => $r->map('0:v:0')->video(bitrate: '200k'))
            ->representation('low', 'vp9', fn (DashRepresentation $r) => $r->map('0:v:0')
                ->resize(width: 80)
                ->video('libvpx-vp9', bitrate: '120k'))
            ->representation('high', 'vp9', fn (DashRepresentation $r) => $r->map('0:v:0')
                ->video('libvpx-vp9', bitrate: '300k'))
            ->representation('audio', 'sound', fn (DashRepresentation $r) => $r->map('0:a:0')->audio(bitrate: '48k'))
            ->sharedHls()
            ->save('vp9/manifest.mpd');
        $disk = Storage::disk('local');
        $xml = new DOMDocument;
        $xml->loadXML($disk->get($result->manifest()->path));
        $codecs = $timelines = [];

        foreach ($xml->getElementsByTagName('Representation') as $representation) {
            $name = $representation->getAttribute('id');
            $codecs[$name] = strtok($representation->getAttribute('codecs'), '.');
            $timelines[$name] = $xml->saveXML($representation->getElementsByTagName('SegmentTimeline')->item(0));
        }

        $this->assertSame(['avc' => 'avc1', 'low' => 'vp09', 'high' => 'vp09', 'audio' => 'mp4a'], $codecs);
        $this->assertSame($timelines['low'], $timelines['high']);
        $this->assertSame(3, preg_match_all('/CODECS="(?:avc1|vp09)\.[^"]+,mp4a\.40\.2"/', $disk->get(
            $result->hlsPlaylist()->path,
        )));
        $this->decode($disk->path($result->manifest()->path), ['-map', '0:v:1', '-map', '0:v:2', '-map', '0:a:0']);
        $this->decode($disk->path($result->hlsPlaylist()->path), ['-map', '0']);
    }

    public function test_corrupt_encoder_inventory_fails_validation_before_any_publication(): void
    {
        $source = $this->source();
        // The encoder succeeds, then a stray file appears beside its segments.
        $wrapper = $this->root.'/ffmpeg-plants-unowned-segment';
        file_put_contents($wrapper, sprintf(<<<'SH'
            #!/bin/sh
            %s "$@" || exit $?
            for last; do :; done
            case "$last" in */index.mpd) printf not-owned > "$(dirname "$last")/unowned.m4s";; esac

            SH, escapeshellarg(config('laravel-ffmpeg.ffmpeg.binaries'))));
        chmod($wrapper, 0700);
        config(['laravel-ffmpeg.ffmpeg.binaries' => $wrapper]);
        $export = (new PendingDashExport($source, 'local', 0.7))
            ->adaptationSet('video', 'video')
            ->representation('stream', 'video', fn ($r) => $r->map('0:v:0'));

        $this->assertThrows(fn () => $export->save('corrupt/manifest.mpd'), function (MediaException $exception) {
            $this->assertSame(Progress::VALIDATION, $exception->phase);
            $this->assertSame('artifact', $exception->category);

            return true;
        });
        $this->assertSame([], Storage::disk('local')->allFiles('corrupt'));
        Event::assertDispatched(Events\ExportFailed::class);
        $this->assertWorkspacesAreCleanedUp();
    }

    public static function invalidConfigurations(): array
    {
        return [
            ['muxer'], ['copy'], ['encoder'], ['mixed-encoders'], ['clip'], ['path'], ['missing-set'], ['video-gop'],
            ['video-params'],
        ];
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configuration_is_rejected_without_io(string $case): void
    {
        Process::fake();
        $export = $this->export(FFMpeg::disk('absent')->open('unread.mp4'));

        $this->expectException(InvalidArgumentException::class);

        match ($case) {
            'muxer' => $export->outputOptions(['-f', 'mp4'])->inspect(),
            'copy' => $export->video('copy')->inspect(),
            'encoder' => $export->video('libx265')->inspect(),
            'mixed-encoders' => $export->representation(
                'vp9',
                'picture',
                fn ($r) => $r->map('0:v:0')->video('libvpx-vp9', bitrate: '200k'),
            )->inspect(),
            'clip' => $export->representation(
                'different',
                'picture',
                fn ($r) => $r->map('0:v:0')->clip(1, 1),
            )->inspect(),
            'path' => $export->representation('../escape', 'picture', fn () => null),
            'missing-set' => $export->representation('unknown', 'undefined', fn () => null),
            'video-gop' => $export->videoOptions(['-g', '120'])->inspect(),
            'video-params' => $export->videoOptions(['-x264-params', 'open-gop=1'])->inspect(),
        };
    }

    public static function invalidInventories(): array
    {
        return array_map(fn ($case) => [$case], [
            'traversal', 'external', 'entity', 'base', 'missing', 'extra', 'empty', 'symlink',
            'repeat', 'unbounded', 'gap', 'dynamic', 'oversize', 'malformed',
        ]);
    }

    #[DataProvider('invalidInventories')]
    public function test_unowned_or_unsafe_manifest_inventory_is_rejected(string $case): void
    {
        $xml = '<?xml version="1.0"?><MPD xmlns="'.DashManifest::NS.'" type="static" mediaPresentationDuration="PT1S">'
            .'<Period><AdaptationSet contentType="video">'
            .'<Representation id="0" mimeType="video/mp4" codecs="avc1.64000c" bandwidth="100000">'
            .'<SegmentTemplate timescale="1000" initialization="init.mp4"'
            .' media="segment-$Number%08d$.m4s" startNumber="1">'
            .'<SegmentTimeline><S t="0" d="1000"/></SegmentTimeline></SegmentTemplate>'
            .'</Representation></AdaptationSet></Period></MPD>';
        $directory = $this->root.'/workspaces/inventory';
        mkdir($directory);
        file_put_contents($directory.'/init.mp4', 'init');
        file_put_contents($directory.'/segment-00000001.m4s', 'media');
        file_put_contents($directory.'/index.mpd', $xml);

        $this->assertCount(1, DashManifest::read($directory.'/index.mpd', 'video')['durations']);

        // The manifest reader refuses files over 16 MiB, so the oversized case is one byte over.
        // A longer file would be truncated on read, and one long whitespace run would trip
        // a limit of libxml, so the padding is spread between the elements instead.
        $oversize = 16 * 1024 * 1024 + 1;
        $gap = intdiv($oversize - strlen($xml), substr_count($xml, '><'));

        $xml = match ($case) {
            'traversal' => str_replace('init.mp4', '../init.mp4', $xml),
            'external' => str_replace('init.mp4', 'https://example.org/init.mp4', $xml),
            'entity' => str_replace('<MPD ', '<!DOCTYPE MPD [<!ENTITY x SYSTEM "file:///etc/passwd">]><MPD ', $xml),
            'base' => str_replace('<Period>', '<BaseURL>https://example.org/</BaseURL><Period>', $xml),
            'repeat' => str_replace('d="1000"', 'd="1000" r="100000"', $xml),
            'unbounded' => str_replace('d="1000"', 'd="1000" r="-1"', $xml),
            'gap' => str_replace('t="0"', 't="1000"', $xml),
            'dynamic' => str_replace('type="static"', 'type="dynamic"', $xml),
            'oversize' => str_pad(
                str_replace('><', '>'.str_repeat(' ', $gap).'<', $xml),
                $oversize,
            ),
            'malformed' => '<MPD>',
            default => $xml,
        };
        file_put_contents($directory.'/index.mpd', $xml);
        match ($case) {
            'missing' => unlink($directory.'/segment-00000001.m4s'),
            'extra' => file_put_contents($directory.'/unowned.m4s', 'extra'),
            'empty' => file_put_contents($directory.'/init.mp4', ''),
            'symlink' => (function () use ($directory) {
                unlink($directory.'/init.mp4');
                symlink($directory.'/segment-00000001.m4s', $directory.'/init.mp4');
            })(),
            default => null,
        };

        $this->expectException(MediaException::class);

        DashManifest::read($directory.'/index.mpd', 'video');
    }
}

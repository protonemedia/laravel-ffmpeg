<?php

namespace ProtoneMedia\LaravelFFMpeg\Support;

use Illuminate\Support\Facades\Facade;
use ProtoneMedia\LaravelFFMpeg\Testing\FakeMedia;
use ProtoneMedia\LaravelFFMpeg\Testing\FFMpegFake;

/**
 * @method static \ProtoneMedia\LaravelFFMpeg\Capabilities capabilities()
 * @method static \ProtoneMedia\LaravelFFMpeg\InputSelector disk(string|\Illuminate\Contracts\Filesystem\Filesystem|null $disk = null)
 * @method static \ProtoneMedia\LaravelFFMpeg\Media open(string|\Illuminate\Http\File|\Illuminate\Http\UploadedFile $path, array $inputOptions = [])
 * @method static \ProtoneMedia\LaravelFFMpeg\Media openUrl(string $url, array $headers = [], bool $download = false, array $inputOptions = [])
 * @method static \ProtoneMedia\LaravelFFMpeg\RtspCamera openRtsp(string $url, string $transport = 'tcp', float $timeout = 15)
 * @method static \ProtoneMedia\LaravelFFMpeg\PendingLiveHls liveHls(string $url, float $segmentDuration = 6, int $window = 6)
 * @method static \ProtoneMedia\LaravelFFMpeg\PendingHlsMerge mergeHls(array $presentations)
 * @method static \Illuminate\Support\Collection<int, \ProtoneMedia\LaravelFFMpeg\Testing\RecordedExport> saved(string|array|\Closure|null $export = null)
 * @method static \Illuminate\Support\Collection<int, \ProtoneMedia\LaravelFFMpeg\Testing\RecordedExport> queued(string|array|\Closure|null $export = null)
 * @method static void assertSaved(string|array|\Closure $export)
 * @method static void assertSavedTimes(string|array|\Closure $export, int $times = 1)
 * @method static void assertNotSaved(string|array|\Closure $export)
 * @method static void assertNothingSaved()
 * @method static void assertQueued(string|array|\Closure $export)
 * @method static void assertQueuedTimes(string|array|\Closure $export, int $times = 1)
 * @method static void assertNotQueued(string|array|\Closure $export)
 * @method static void assertNothingQueued()
 * @method static \ProtoneMedia\LaravelFFMpeg\Testing\FFMpegFake failSaving(string $path, string $category = 'exit', ?string $diagnostics = null, ?int $times = null)
 * @method static \ProtoneMedia\LaravelFFMpeg\Testing\FFMpegFake withCapabilities(array $capabilities)
 * @method static \ProtoneMedia\LaravelFFMpeg\Testing\FFMpegFake preventStrayMedia(bool $prevent = true)
 *
 * @see MediaOpenerFactory
 * @see FFMpegFake
 */
class FFMpeg extends Facade
{
    /**
     * Replace FFmpeg and FFprobe with a fake that answers with the given input media.
     *
     * Calling it again keeps the recorded exports and adds the new inputs ahead of the earlier ones.
     *
     * @param  array<string, FakeMedia>  $inputs
     */
    public static function fake(array $inputs = []): FFMpegFake
    {
        $fake = static::isFake()
            ? static::getFacadeRoot()->describe($inputs)
            : new FFMpegFake(static::getFacadeRoot(), $inputs);

        static::swap($fake);

        return $fake;
    }

    /**
     * Describe a fake video with an optional stereo audio track.
     */
    public static function video(
        float $duration = 10,
        int $width = 1920,
        int $height = 1080,
        float $frameRate = 30,
        string $codec = 'h264',
        bool $audio = true,
    ): FakeMedia {
        return FakeMedia::video($duration, $width, $height, $frameRate, $codec, $audio);
    }

    /**
     * Describe a fake audio file.
     */
    public static function audio(
        float $duration = 10,
        int $channels = 2,
        int $sampleRate = 48000,
        string $codec = 'aac',
    ): FakeMedia {
        return FakeMedia::audio($duration, $channels, $sampleRate, $codec);
    }

    /**
     * Describe a fake PNG or JPEG image.
     */
    public static function image(int $width = 1920, int $height = 1080, string $codec = 'png'): FakeMedia
    {
        return FakeMedia::image($width, $height, $codec);
    }

    /**
     * Describe a fake input with the given FFprobe output.
     */
    public static function metadata(array $ffprobe): FakeMedia
    {
        return FakeMedia::metadata($ffprobe);
    }

    /**
     * Describe a fake input that fails in the given phase, such as a corrupt upload.
     */
    public static function failure(
        string $phase = 'probing',
        string $category = 'input',
        ?string $diagnostics = null,
    ): FakeMedia {
        return FakeMedia::failure($phase, $category, $diagnostics);
    }

    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return 'laravel-ffmpeg';
    }
}

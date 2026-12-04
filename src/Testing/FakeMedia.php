<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Testing\File;
use Illuminate\Http\Testing\MimeType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * The FFprobe metadata the fake reports for an input, and the failure it raises, if any.
 */
class FakeMedia
{
    /**
     * The container format of each file extension the fake writes.
     *
     * @internal
     */
    public const array FORMATS = [
        'mp4' => 'mov,mp4,m4a,3gp,3g2,mj2', 'm4v' => 'mov,mp4,m4a,3gp,3g2,mj2', 'm4a' => 'mov,mp4,m4a,3gp,3g2,mj2',
        'm4s' => 'mov,mp4,m4a,3gp,3g2,mj2', 'mov' => 'mov,mp4,m4a,3gp,3g2,mj2', 'mkv' => 'matroska,webm',
        'mka' => 'matroska,webm', 'webm' => 'matroska,webm', 'ts' => 'mpegts', 'mp3' => 'mp3', 'wav' => 'wav',
        'ogg' => 'ogg', 'opus' => 'ogg', 'flac' => 'flac', 'aac' => 'aac', 'gif' => 'gif', 'nut' => 'nut',
        'avi' => 'avi', 'png' => 'png_pipe', 'jpg' => 'jpeg_pipe', 'jpeg' => 'jpeg_pipe', 'srt' => 'srt',
        'vtt' => 'webvtt', 'ass' => 'ass', 'ssa' => 'ass',
    ];

    /**
     * The audio codec of each audio file extension.
     */
    protected const array AUDIO_CODECS = [
        'mp3' => 'mp3', 'wav' => 'pcm_s16le', 'm4a' => 'aac', 'aac' => 'aac', 'flac' => 'flac', 'ogg' => 'vorbis',
        'oga' => 'vorbis', 'opus' => 'opus',
    ];

    /**
     * The first line of every media file the fake writes, followed by its metadata and failure as JSON.
     */
    protected const string MARKER = "LARAVEL-FFMPEG-FAKE\n";

    /**
     * Create a new fake media instance.
     *
     * @param  array{format: array, streams: list<array>, chapters?: list<array>}  $metadata
     * @param  array{phase: string, category: string, diagnostics: string}|null  $failure
     */
    public function __construct(public readonly array $metadata, public readonly ?array $failure = null)
    {
        if (! isset($metadata['format'], $metadata['streams']) || ! array_is_list($metadata['streams'])) {
            throw new InvalidArgumentException('Fake metadata must have a format and a list of streams.');
        }
    }

    /**
     * Describe a video with an optional stereo audio track.
     */
    public static function video(
        float $duration = 10,
        int $width = 1920,
        int $height = 1080,
        float $frameRate = 30,
        string $codec = 'h264',
        bool $audio = true,
    ): self {
        $streams = [static::stream('video', [
            'codec_name' => $codec, 'width' => $width, 'height' => $height,
            'avg_frame_rate' => static::rate($frameRate), 'duration' => $duration,
        ])];

        if ($audio) {
            $streams[] = static::stream('audio', ['duration' => $duration]);
        }

        return new self(static::document($streams, $duration, 'mp4'));
    }

    /**
     * Describe an audio file.
     */
    public static function audio(
        float $duration = 10,
        int $channels = 2,
        int $sampleRate = 48000,
        string $codec = 'aac',
    ): self {
        $stream = static::stream('audio', [
            'codec_name' => $codec, 'channels' => $channels, 'sample_rate' => $sampleRate, 'duration' => $duration,
        ]);

        $extension = array_search($codec, self::AUDIO_CODECS, true) ?: 'm4a';

        return new self(static::document([$stream], $duration, $extension));
    }

    /**
     * Describe a still PNG or JPEG image.
     */
    public static function image(int $width = 1920, int $height = 1080, string $codec = 'png'): self
    {
        $codec = in_array(strtolower($codec), ['jpg', 'jpeg', 'mjpeg'], true) ? 'mjpeg' : $codec;

        $stream = static::stream('video', [
            'codec_name' => $codec, 'width' => $width, 'height' => $height, 'avg_frame_rate' => '0/0',
            'r_frame_rate' => '25/1', 'duration' => null,
        ]);

        return new self(static::document([$stream], null, $codec === 'mjpeg' ? 'jpg' : 'png'));
    }

    /**
     * Describe a subtitle file with the given extension.
     *
     * @internal
     */
    public static function subtitles(string $extension): self
    {
        $stream = static::stream('subtitle', [
            'codec_name' => match ($extension) {
                'srt' => 'subrip', 'ass', 'ssa' => 'ass', default => 'webvtt',
            },
        ]);

        return new self(static::document([$stream], null, $extension));
    }

    /**
     * Describe an input with the given FFprobe output.
     */
    public static function metadata(array $ffprobe): self
    {
        return new self($ffprobe + ['chapters' => []]);
    }

    /**
     * Describe an input that fails in the given phase, such as a corrupt upload.
     */
    public static function failure(
        string $phase = 'probing',
        string $category = 'input',
        ?string $diagnostics = null,
    ): self {
        if (! in_array($phase, ['probing', 'analysis', 'encoding'], true)) {
            throw new InvalidArgumentException(
                "The fake failure phase [{$phase}] must be probing, analysis or encoding."
            );
        }

        // Each category has the diagnostics FFmpeg writes for it, which the package reads
        // to classify the failure, so the exception matches the one production throws.
        $diagnostics ??= match ($category) {
            'input' => '[input]: Invalid data found when processing input',
            'dimensions' => FakeProcess::diagnostic('libx264', 'width not divisible by 2 (1919x1080)'),
            'encoder' => "Unknown encoder 'libx264'",
            'exit', 'timeout', 'signal' => '',
            default => throw new InvalidArgumentException(
                "The fake failure category [{$category}] must be input, dimensions, encoder, exit, timeout or signal."
            ),
        };

        return new self(static::video()->metadata, [
            'phase' => $phase,
            'category' => $category,
            'diagnostics' => $diagnostics,
        ]);
    }

    /**
     * Describe a real PNG or JPEG image at its own size, if the given path is one.
     *
     * @internal
     */
    public static function realImage(string $path): ?self
    {
        $image = ! str_contains($path, '://') && is_file($path) ? @getimagesize($path) : false;

        if ($image === false || ! in_array($image[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }

        return static::image($image[0], $image[1], $image[2] === IMAGETYPE_PNG ? 'png' : 'mjpeg');
    }

    /**
     * Describe an input that nothing else describes from its extension.
     *
     * An image, audio or subtitle extension gets an image, audio or subtitle file, and anything
     * else is a ten-second 1080p video with stereo audio.
     *
     * @internal
     */
    public static function guess(string $path): self
    {
        $extension = strtolower(pathinfo(parse_url($path, PHP_URL_PATH) ?: $path, PATHINFO_EXTENSION));

        if (in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            return static::image(codec: $extension);
        }

        if (in_array($extension, ['srt', 'vtt', 'ass', 'ssa'], true)) {
            return static::subtitles($extension);
        }

        if (isset(self::AUDIO_CODECS[$extension])) {
            return static::audio(codec: self::AUDIO_CODECS[$extension]);
        }

        return static::video();
    }

    /**
     * Write a placeholder media file that carries the given metadata and failure.
     *
     * @internal
     */
    public static function write(string $path, array $metadata, ?array $failure = null): void
    {
        (new Filesystem)->put($path, static::contents($metadata, $failure));
    }

    /**
     * Create an uploaded file that carries this media, so every copy the application stores probes the same.
     *
     * Like a real upload, the file reports a MIME type that matches its streams, such as video/mp4 for a video.
     */
    public function upload(string $name): File
    {
        $types = array_column($this->metadata['streams'], 'codec_type');
        $kind = in_array('video', $types, true) ? 'video' : Arr::first($types, default: '');

        $mimeType = Arr::first(
            MimeType::getMimeTypes()->getMimeTypes(pathinfo($name, PATHINFO_EXTENSION)),
            fn (string $mimeType): bool => str_starts_with($mimeType, "{$kind}/"),
        );

        return UploadedFile::fake()
            ->createWithContent($name, $this->uploadContents())
            ->mimeType($mimeType ?? MimeType::from($name));
    }

    /**
     * Get the contents of an upload of this media.
     *
     * A still image uploads as a real PNG or JPEG of its size, so Laravel's image and dimensions
     * rules can validate it, while any other media uploads as a placeholder with its metadata.
     */
    protected function uploadContents(): string
    {
        $format = $this->metadata['format']['format_name'] ?? null;

        if ($this->failure !== null || ! in_array($format, ['png_pipe', 'jpeg_pipe'], true)) {
            return static::contents($this->metadata, $this->failure);
        }

        ['width' => $width, 'height' => $height] = $this->metadata['streams'][0];

        return $format === 'png_pipe' ? FakeImage::png($width, $height) : FakeImage::jpeg($width, $height);
    }

    /**
     * Get the contents of a placeholder media file that carries the given metadata and failure.
     */
    protected static function contents(array $metadata, ?array $failure): string
    {
        return self::MARKER.json_encode(['metadata' => $metadata, 'failure' => $failure], JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Read the metadata of a placeholder media file the fake wrote, if the given path is one.
     *
     * Copies of the file carry the metadata too, such as a published export that is opened again.
     *
     * @internal
     */
    public static function read(string $path): ?self
    {
        if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $file = fopen($path, 'rb');

        try {
            if (fread($file, strlen(self::MARKER)) !== self::MARKER) {
                return null;
            }

            $data = json_decode((string) fgets($file), true);
        } finally {
            fclose($file);
        }

        return is_array($data) ? new self($data['metadata'], $data['failure']) : null;
    }

    /**
     * Get an FFprobe stream of the given type with the given attributes.
     *
     * Numbers are formatted the way FFprobe prints them, and attributes set to null are left out.
     *
     * @internal
     */
    public static function stream(string $type, array $attributes = []): array
    {
        $defaults = match ($type) {
            'video' => [
                'codec_name' => 'h264', 'width' => 1920, 'height' => 1080, 'sample_aspect_ratio' => '1:1',
                'pix_fmt' => 'yuv420p', 'r_frame_rate' => null, 'avg_frame_rate' => '30/1',
            ],
            'audio' => [
                'codec_name' => 'aac', 'sample_fmt' => 'fltp', 'sample_rate' => 48000, 'channels' => 2,
                'channel_layout' => null,
            ],
            'subtitle' => ['codec_name' => 'webvtt'],
            default => ['codec_name' => 'bin_data'],
        };

        $stream = ['codec_type' => $type] + array_replace($defaults, $attributes);
        $stream['r_frame_rate'] ??= $type === 'video' ? $stream['avg_frame_rate'] : null;
        $stream['channel_layout'] ??= $type === 'audio' ? static::layout($stream['channels']) : null;
        $stream['sample_rate'] = isset($stream['sample_rate']) ? (string) $stream['sample_rate'] : null;
        $stream['start_time'] = sprintf('%.6F', $stream['start_time'] ?? 0);
        $stream['duration'] = isset($stream['duration']) ? sprintf('%.6F', $stream['duration']) : null;
        $stream['disposition'] = ($stream['disposition'] ?? []) + ['default' => 1, 'forced' => 0, 'attached_pic' => 0];
        $stream['tags'] = ($stream['tags'] ?? []) + ['language' => 'und'];

        return array_filter($stream, fn (mixed $value): bool => $value !== null);
    }

    /**
     * Get FFprobe output with the given streams, duration and file extension.
     *
     * @internal
     */
    public static function document(array $streams, ?float $duration, string $extension, float $start = 0): array
    {
        foreach (array_values($streams) as $index => $stream) {
            $streams[$index] = ['index' => $index] + $stream;
        }

        return [
            'streams' => array_values($streams),
            'chapters' => [],
            'format' => array_filter([
                'filename' => '',
                'nb_streams' => count($streams),
                'format_name' => self::FORMATS[$extension] ?? $extension,
                'start_time' => sprintf('%.6F', $start),
                'duration' => $duration === null ? null : sprintf('%.6F', $duration),
                'probe_score' => 100,
                'tags' => [],
            ], fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * Get the FFprobe frame rate fraction of the given frames per second.
     *
     * @internal
     */
    public static function rate(float $frameRate): string
    {
        if (floor($frameRate) === $frameRate) {
            return ((int) $frameRate).'/1';
        }

        // NTSC rates such as 29.97 are exact multiples of 1000/1001, which is how FFprobe
        // reports them, so we will recognize them before falling back to milliseconds.
        $ntsc = $frameRate * 1.001;

        if (abs($ntsc - round($ntsc)) < 0.01) {
            return ((int) round($ntsc) * 1000).'/1001';
        }

        return ((int) round($frameRate * 1000)).'/1000';
    }

    /**
     * Get the FFprobe channel layout name of the given number of channels.
     */
    protected static function layout(int $channels): string
    {
        return match ($channels) {
            1 => 'mono', 2 => 'stereo', 6 => '5.1', 8 => '7.1', default => "{$channels} channels",
        };
    }
}

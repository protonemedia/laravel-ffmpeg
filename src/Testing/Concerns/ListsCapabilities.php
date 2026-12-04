<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing\Concerns;

/**
 * Answers the commands that ask the fake FFmpeg build for its version or one of its capability listings.
 *
 * @internal
 */
trait ListsCapabilities
{
    /**
     * The release the fake binaries report.
     */
    protected const string RELEASE = '9.0.2';

    /**
     * The options that ask a binary for its version or one of its capability listings.
     */
    protected const array LISTINGS = [
        '-version', '-protocols', '-encoders', '-muxers', '-filters', '-bsfs', '-hwaccels',
    ];

    /**
     * The input and output protocols the fake binaries list.
     */
    protected const array PROTOCOLS = [
        'input' => [
            'concat', 'crypto', 'data', 'file', 'http', 'https', 'pipe', 'rtmp', 'rtp', 'rtsp', 'tcp', 'tls', 'udp',
        ],
        'output' => ['crypto', 'file', 'http', 'https', 'pipe', 'rtp', 'tcp', 'tls', 'udp'],
    ];

    /**
     * The video, audio and subtitle encoders the fake FFmpeg lists.
     */
    protected const array ENCODERS = [
        'V' => ['libx264', 'libx265', 'libvpx', 'libvpx-vp9', 'libsvtav1', 'libaom-av1', 'mjpeg', 'png', 'gif', 'ffv1'],
        'A' => ['aac', 'libmp3lame', 'libopus', 'libvorbis', 'flac', 'pcm_s16le', 'pcm_f64le'],
        'S' => ['webvtt', 'mov_text', 'ass', 'srt'],
    ];

    /**
     * The muxers the fake FFmpeg lists.
     */
    protected const array MUXERS = [
        'adts', 'dash', 'flac', 'gif', 'hls', 'image2', 'ipod', 'matroska', 'mov', 'mp3', 'mp4', 'mpegts', 'null',
        'nut', 'ogg', 'opus', 's16le', 'wav', 'webm', 'webvtt',
    ];

    /**
     * The filters the fake FFmpeg lists.
     */
    protected const array FILTERS = [
        'adelay', 'aformat', 'amix', 'anull', 'apad', 'aresample', 'asetpts', 'atempo', 'atrim', 'colorchannelmixer',
        'concat', 'crop', 'drawbox', 'drawtext', 'format', 'fps', 'hstack', 'loudnorm', 'movie', 'overlay', 'pad',
        'palettegen', 'paletteuse', 'scale', 'setpts', 'settb', 'showwavespic', 'split', 'subtitles', 'tile', 'tpad',
        'transpose', 'trim', 'volume', 'volumedetect', 'vstack',
    ];

    /**
     * The bitstream filters the fake FFmpeg lists.
     */
    protected const array BITSTREAM_FILTERS = ['aac_adtstoasc', 'h264_mp4toannexb', 'hevc_mp4toannexb', 'null'];

    /**
     * Get the version or capability listing the command asks for, if it asks for one.
     */
    protected function listing(string $tool): ?string
    {
        $option = collect($this->command)->first(fn (string $token): bool => in_array($token, self::LISTINGS, true));

        return match ($option) {
            '-version' => "{$tool} version ".self::RELEASE." Copyright (c) 2000-2026 the FFmpeg developers\n",
            '-protocols' => "Supported file protocols:\nInput:\n  "
                .implode("\n  ", $this->listed('input_protocols', self::PROTOCOLS['input']))
                ."\nOutput:\n  ".implode("\n  ", $this->listed('output_protocols', self::PROTOCOLS['output']))."\n",
            '-encoders' => $this->encoders(),
            '-muxers' => $this->table('Formats:', '  E  %-15s Fake muxer', $this->listed('muxers', self::MUXERS)),
            '-filters' => $this->table(
                'Filters:',
                ' .. %-16s V->V       Fake filter',
                $this->listed('filters', self::FILTERS),
            ),
            '-bsfs' => "Bitstream filters:\n"
                .implode("\n", $this->listed('bitstream_filters', self::BITSTREAM_FILTERS))."\n",
            '-hwaccels' => implode("\n", [
                'Hardware acceleration methods:', ...$this->listed('hardware_accelerators', []),
            ])."\n\n",
            default => null,
        };
    }

    /**
     * Get the encoder listing of the fake FFmpeg.
     */
    protected function encoders(): string
    {
        $rows = [];

        foreach (self::ENCODERS as $type => $encoders) {
            foreach ($encoders as $encoder) {
                $rows[] = sprintf(' %s....D %-20s Fake encoder', $type, $encoder);
            }
        }

        $defaults = array_merge(...array_values(self::ENCODERS));

        // The package reads only the names of the encoders, so we will list the added ones as video.
        foreach (array_diff($this->fake->addedCapabilities('encoders'), $defaults) as $encoder) {
            $rows[] = sprintf(' V....D %-20s Fake encoder', $encoder);
        }

        return "Encoders:\n V..... = Video\n A..... = Audio\n S..... = Subtitle\n ------\n".implode("\n", $rows)."\n";
    }

    /**
     * Get the names the fake lists in the given capability category: its defaults and those the test added.
     *
     * @param  list<string>  $defaults
     * @return list<string>
     */
    protected function listed(string $category, array $defaults): array
    {
        return array_values(array_unique([...$defaults, ...$this->fake->addedCapabilities($category)]));
    }

    /**
     * Get a capability listing with the given header and one row in the given format per name.
     *
     * @param  list<string>  $names
     */
    protected function table(string $header, string $format, array $names): string
    {
        $rows = array_map(fn (string $name): string => sprintf($format, $name), $names);

        return "{$header}\n ------\n".implode("\n", $rows)."\n";
    }
}

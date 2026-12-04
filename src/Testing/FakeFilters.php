<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

/**
 * Simulates how filters change the streams of a fake FFmpeg command, without decoding anything.
 *
 * A stream is an array with a type, codec, width, height, frame rate, sample rate, channels and a
 * duration in seconds, which is INF for an input that loops. Filters the fake does not know leave
 * the stream unchanged, so an unexpected graph never fails a test.
 *
 * @internal
 */
class FakeFilters
{
    /**
     * The filters that draw audio as video.
     */
    protected const array AUDIO_VISUALIZATIONS = ['showwavespic', 'showwaves', 'showspectrumpic', 'showspectrum'];

    /**
     * Split the given value at each separator outside of quotes, brackets and parentheses.
     *
     * @return list<string>
     */
    public static function split(string $value, string $separator): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $quoted = false;

        for ($index = 0; $index < strlen($value); $index++) {
            $character = $value[$index];

            if ($character === '\\' && $index + 1 < strlen($value)) {
                $index++;

                $current .= $character.$value[$index];

                continue;
            }

            if ($character === "'") {
                $quoted = ! $quoted;
            } elseif (! $quoted && in_array($character, ['(', '['], true)) {
                $depth++;
            } elseif (! $quoted && in_array($character, [')', ']'], true)) {
                $depth = max(0, $depth - 1);
            }

            if ($character === $separator && ! $quoted && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $character;
        }

        return [...$parts, $current];
    }

    /**
     * Get the streams of the given inputs that match the given FFmpeg stream specifier.
     *
     * @param  list<array<string, mixed>>  $streams
     * @return list<array<string, mixed>>
     */
    public static function select(array $streams, string $specifier): array
    {
        if ($specifier === '') {
            return $streams;
        }

        if (ctype_digit($specifier)) {
            return collect($streams)
                ->filter(fn (array $stream): bool => $stream['index'] === (int) $specifier)
                ->values()
                ->all();
        }

        [$type, $number] = array_pad(explode(':', $specifier, 2), 2, null);
        $language = null;

        // A metadata specifier, such as a:m:language:eng, selects the streams with that language tag.
        if ($number !== null && preg_match('/\Am:language:([^:]+)\z/', $number, $match)) {
            [$number, $language] = [null, $match[1]];
        }

        $matching = collect($streams)
            ->filter(fn (array $stream): bool => match ($type) {
                'v' => $stream['type'] === 'video',
                'V' => $stream['type'] === 'video' && ! ($stream['disposition']['attached_pic'] ?? 0),
                'a' => $stream['type'] === 'audio',
                's' => $stream['type'] === 'subtitle',
                'd' => $stream['type'] === 'data',
                default => false,
            })
            ->filter(fn (array $stream): bool => $language === null
                || ($stream['tags']['language'] ?? 'und') === $language)
            ->values()
            ->all();

        if ($number === null || ! ctype_digit($number)) {
            return $matching;
        }

        return isset($matching[(int) $number]) ? [$matching[(int) $number]] : [];
    }

    /**
     * Simulate the given complex filter graph and get the stream each output label carries.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @return array<string, array<string, mixed>>
     */
    public static function graph(?string $graph, array $inputs): array
    {
        $labels = [];

        if ($graph === null) {
            return $labels;
        }

        foreach (static::split($graph, ';') as $chain) {
            if (! preg_match('/\A\s*((?:\[[^\]]*\]\s*)*)(.*?)\s*((?:\[[^\]]*\]\s*)*)\z/s', $chain, $match)) {
                continue;
            }

            $sources = collect(static::pads($match[1]))
                ->map(fn (string $pad): ?array => static::pad($pad, $inputs, $labels))
                ->filter()
                ->values()
                ->all();

            $outputs = static::pads($match[3]);
            $streams = static::chain($match[2], $sources, count($outputs));

            foreach ($streams as $index => $stream) {
                $labels[$outputs[$index]] = $stream;
            }
        }

        return $labels;
    }

    /**
     * Get the label names of the given pads, such as [0:v:0][logo].
     *
     * @return list<string>
     */
    protected static function pads(string $pads): array
    {
        preg_match_all('/\[([^\]]*)\]/', $pads, $matches);

        return $matches[1];
    }

    /**
     * Get the stream an input pad reads, from an input stream or an earlier label.
     *
     * @param  list<list<array<string, mixed>>>  $inputs
     * @param  array<string, array<string, mixed>>  $labels
     */
    protected static function pad(string $pad, array $inputs, array $labels): ?array
    {
        if (isset($labels[$pad])) {
            return $labels[$pad];
        }

        if (! preg_match('/\A(\d+)(?::(.*))?\z/', $pad, $match)) {
            return null;
        }

        return static::select($inputs[(int) $match[1]] ?? [], $match[2] ?? '')[0] ?? null;
    }

    /**
     * Simulate the filters of one chain and get the stream of each of its output pads.
     *
     * @param  list<array<string, mixed>>  $sources
     * @return list<array<string, mixed>>
     */
    protected static function chain(string $filters, array $sources, int $outputs): array
    {
        $filters = static::split($filters, ',');
        [$name, $options] = static::parse($filters[0]);

        if ($name === 'concat') {
            $streams = static::concat($sources, $options);

            array_shift($filters);
        } else {
            $streams = [$sources[0] ?? static::source($name, $options)];
        }

        foreach ($filters as $filter) {
            $streams[0] = static::apply($streams[0], $filter, count($sources));
        }

        // Filters such as split and asplit copy their input to every output pad, so each
        // pad without a stream of its own carries a copy of the last simulated stream.
        return array_map(fn (int $index): array => $streams[$index] ?? end($streams), range(0, max(0, $outputs - 1)));
    }

    /**
     * Get the stream a source filter without inputs generates, such as movie or anullsrc.
     */
    protected static function source(string $name, array $options): array
    {
        $audio = in_array($name, ['anullsrc', 'sine', 'aevalsrc', 'amovie'], true);

        return static::stream($audio ? 'audio' : 'video', duration: INF) + ($name === 'movie' ? [
            'width' => 16, 'height' => 16,
        ] : []);
    }

    /**
     * Get an empty stream of the given type.
     *
     * @return array<string, mixed>
     */
    public static function stream(string $type, float $duration = 10, int $index = 0): array
    {
        return [
            'index' => $index, 'type' => $type, 'codec' => match ($type) {
                'video' => 'h264', 'audio' => 'aac', 'subtitle' => 'webvtt', default => 'bin_data',
            },
            'width' => $type === 'video' ? 1920 : null, 'height' => $type === 'video' ? 1080 : null,
            'frameRate' => $type === 'video' ? 30.0 : null, 'sampleRate' => $type === 'audio' ? 48000 : null,
            'channels' => $type === 'audio' ? 2 : null, 'duration' => $duration, 'bitrate' => null,
            'pixelFormat' => $type === 'video' ? 'yuv420p' : null, 'rotation' => null, 'disposition' => [],
            'tags' => [],
        ];
    }

    /**
     * Join the segments of a concat filter into its video and audio outputs.
     *
     * @param  list<array<string, mixed>>  $sources
     * @return list<array<string, mixed>>
     */
    protected static function concat(array $sources, array $options): array
    {
        $count = (int) ($options['n'] ?? 2);
        $width = (int) ($options['v'] ?? 1) + (int) ($options['a'] ?? 0);
        $streams = [];

        for ($pad = 0; $pad < max(1, $width); $pad++) {
            $segments = array_filter(
                range(0, $count - 1),
                fn (int $segment): bool => isset($sources[$segment * $width + $pad]),
            );

            if ($segments === []) {
                continue;
            }

            $stream = $sources[$pad] ?? $sources[$segments[0] * $width + $pad];
            $stream['duration'] = array_sum(array_map(
                fn (int $segment): float => $sources[$segment * $width + $pad]['duration'],
                $segments,
            ));
            $streams[] = $stream;
        }

        return $streams === [] ? [static::stream('video')] : $streams;
    }

    /**
     * Apply each filter of the given comma-separated chain to the stream.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    public static function applyChain(array $stream, ?string $chain): array
    {
        if ($chain === null || $chain === '') {
            return $stream;
        }

        foreach (static::split($chain, ',') as $filter) {
            $stream = static::apply($stream, $filter);
        }

        return $stream;
    }

    /**
     * Apply one filter to the stream.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function apply(array $stream, string $filter, int $inputs = 1): array
    {
        [$name, $options] = static::parse($filter);

        return match ($name) {
            'scale' => static::scale($stream, $options),
            'pad', 'crop' => static::cropOrPad($stream, $name, $options),
            'transpose' => [...$stream, 'width' => $stream['height'], 'height' => $stream['width']],
            'hstack' => [...$stream, 'width' => $stream['width'] * (int) ($options['inputs'] ?? $inputs)],
            'vstack' => [...$stream, 'height' => $stream['height'] * (int) ($options['inputs'] ?? $inputs)],
            'tile' => static::tile($stream, $options),
            'fps' => [...$stream, 'frameRate' => static::number($options['fps'] ?? $options[0] ?? null)
                ?? $stream['frameRate']],
            'palettegen' => [...$stream, 'type' => 'video', 'width' => 16, 'height' => 16],
            'trim', 'atrim' => static::trim($stream, $options),
            'setpts', 'asetpts' => static::retime($stream, (string) ($options['expr'] ?? $options[0] ?? '')),
            'atempo' => static::tempo($stream, $options),
            'aresample' => static::resample($stream, $options),
            'aformat' => static::audioFormat($stream, $options),
            'pan' => [...$stream, 'channels' => static::channels(explode('|', (string) ($options[0] ?? ''))[0])
                ?? $stream['channels']],
            default => in_array($name, self::AUDIO_VISUALIZATIONS, true)
                ? static::visualize($stream, $options)
                : $stream,
        };
    }

    /**
     * Parse a filter into its name and its named and positional options.
     *
     * @return array{0: string, 1: array<int|string, string>}
     */
    public static function parse(string $filter): array
    {
        [$name, $arguments] = array_pad(explode('=', trim($filter), 2), 2, null);
        $options = [];

        if ($arguments === null || $arguments === '') {
            return [$name, $options];
        }

        foreach (static::split($arguments, ':') as $index => $option) {
            [$key, $value] = array_pad(explode('=', $option, 2), 2, null);

            if ($value === null) {
                $options[$index] = $key;
            } else {
                $options[$key] = $value;
            }
        }

        return [$name, $options];
    }

    /**
     * Scale the video to the requested size, keeping the aspect ratio for negative dimensions.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function scale(array $stream, array $options): array
    {
        $size = $options['size'] ?? $options['s'] ?? null;

        if ($size === null && isset($options[0]) && preg_match('/\A\d+x\d+\z/', $options[0])) {
            $size = $options[0];
        }

        $width = $options['w'] ?? $options['width'] ?? $options[0] ?? null;
        $height = $options['h'] ?? $options['height'] ?? $options[1] ?? null;

        if ($size !== null) {
            [$width, $height] = explode('x', $size);
        }

        $width = static::dimension($width, $stream);
        $height = static::dimension($height, $stream);

        if ($width === null || $height === null || $stream['width'] === null || $stream['height'] === null) {
            return $stream;
        }

        $fit = $options['force_original_aspect_ratio'] ?? null;

        if ($width > 0 && $height > 0 && in_array($fit, ['decrease', 'increase'], true)) {
            return static::fit($stream, $width, $height, $fit, max(1, (int) ($options['force_divisible_by'] ?? 1)));
        }

        if ($width <= 0 && $height <= 0) {
            return $stream;
        }

        // A negative dimension keeps the aspect ratio and rounds to a multiple of its value,
        // as -2 does for the even sizes that 4:2:0 encoders such as libx264 require.
        $ratio = $stream['width'] / $stream['height'];

        return [
            ...$stream,
            'width' => $width > 0 ? $width : static::multiple($height * $ratio, -$width),
            'height' => $height > 0 ? $height : static::multiple($width / $ratio, -$height),
        ];
    }

    /**
     * Scale the video to fit inside or cover the given size, keeping its aspect ratio.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function fit(array $stream, int $width, int $height, string $fit, int $divisor): array
    {
        $horizontal = $width / $stream['width'];
        $vertical = $height / $stream['height'];
        $ratio = $fit === 'decrease' ? min($horizontal, $vertical) : max($horizontal, $vertical);

        return [
            ...$stream,
            'width' => static::multiple($stream['width'] * $ratio, $divisor),
            'height' => static::multiple($stream['height'] * $ratio, $divisor),
        ];
    }

    /**
     * Set the video to the given size, as pad and crop do.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function resize(array $stream, ?string $width, ?string $height): array
    {
        $width = static::dimension($width, $stream);
        $height = static::dimension($height, $stream);

        return [
            ...$stream,
            'width' => $width !== null && $width > 0 ? $width : $stream['width'],
            'height' => $height !== null && $height > 0 ? $height : $stream['height'],
        ];
    }

    /**
     * Crop or pad the video to the size of the filter, failing like FFmpeg when the size is out of bounds.
     *
     * @param  array<string, mixed>  $stream
     * @param  array<int|string, string>  $options
     * @return array<string, mixed>
     */
    protected static function cropOrPad(array $stream, string $filter, array $options): array
    {
        $sized = static::resize(
            $stream,
            $options['w'] ?? $options['width'] ?? $options[0] ?? null,
            $options['h'] ?? $options['height'] ?? $options[1] ?? null,
        );

        // A crop cannot be larger than its input and a pad cannot be smaller, so FFmpeg
        // fails to configure the filter graph, which the process reports as an error
        // before it writes anything to the output.
        $larger = $sized['width'] > $stream['width'] || $sized['height'] > $stream['height'];
        $smaller = $sized['width'] < $stream['width'] || $sized['height'] < $stream['height'];

        $error = match (true) {
            $filter === 'crop' && $larger => 'Invalid too big or non positive size for width '
                ."'{$sized['width']}' or height '{$sized['height']}'",
            $filter === 'pad' && $smaller => 'Padded dimensions cannot be smaller than input dimensions.',
            default => null,
        };

        if ($error === null) {
            return $sized;
        }

        return [...$sized, 'error' => FakeProcess::diagnostic("Parsed_{$filter}_0", $error)];
    }

    /**
     * Change the duration of the audio by the tempo of an atempo filter.
     *
     * @param  array<string, mixed>  $stream
     * @param  array<int|string, string>  $options
     * @return array<string, mixed>
     */
    protected static function tempo(array $stream, array $options): array
    {
        $tempo = static::number($options[0] ?? null);

        return [...$stream, 'duration' => $stream['duration'] / ($tempo ?: 1)];
    }

    /**
     * Change the sample rate of the audio to the rate of an aresample filter, if it names one.
     *
     * @param  array<string, mixed>  $stream
     * @param  array<int|string, string>  $options
     * @return array<string, mixed>
     */
    protected static function resample(array $stream, array $options): array
    {
        $rate = static::number($options['osr'] ?? $options['out_sample_rate'] ?? $options[0] ?? null);

        return [...$stream, 'sampleRate' => $rate ? (int) $rate : $stream['sampleRate']];
    }

    /**
     * Get the pixels of a dimension expression, or null when the fake cannot evaluate it.
     *
     * Plain numbers, iw, ih, and iw or ih multiplied or divided by a number are supported.
     *
     * @param  array<string, mixed>  $stream
     */
    protected static function dimension(?string $expression, array $stream): ?int
    {
        if ($expression === null || $stream['width'] === null) {
            return null;
        }

        if (preg_match('/\A-?\d+\z/', $expression)) {
            return (int) $expression;
        }

        if (! preg_match('/\A(iw|ih|in_w|in_h)(?:([*\/])(\d+(?:\.\d+)?))?\z/', $expression, $match)) {
            return null;
        }

        $value = in_array($match[1], ['iw', 'in_w'], true) ? $stream['width'] : $stream['height'];

        return match ($match[2] ?? '') {
            '*' => (int) round($value * $match[3]),
            '/' => (int) round($value / $match[3]),
            default => $value,
        };
    }

    /**
     * Round the given size to the nearest multiple of the divisor.
     */
    protected static function multiple(float $size, int $divisor): int
    {
        return max($divisor, (int) (round($size / $divisor) * $divisor));
    }

    /**
     * Lay out the frames in a grid, as the tile filter does for storyboard sheets.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function tile(array $stream, array $options): array
    {
        [$columns, $rows] = array_map(intval(...), explode('x', $options['layout'] ?? $options[0] ?? '6x5') + [1 => 5]);
        $margin = (int) ($options['margin'] ?? 0);
        $padding = (int) ($options['padding'] ?? 0);

        return [
            ...$stream,
            'width' => $columns * $stream['width'] + 2 * $margin + ($columns - 1) * $padding,
            'height' => $rows * $stream['height'] + 2 * $margin + ($rows - 1) * $padding,
        ];
    }

    /**
     * Cut the stream to the start, end, and duration of a trim filter.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function trim(array $stream, array $options): array
    {
        $start = static::number($options['start'] ?? $options[0] ?? null) ?? 0;
        $end = static::number($options['end'] ?? $options[1] ?? null) ?? $stream['duration'];
        $duration = min($stream['duration'], $end) - $start;

        if (($length = static::number($options['duration'] ?? null)) !== null) {
            $duration = min($duration, $length);
        }

        return [...$stream, 'duration' => max(0, $duration)];
    }

    /**
     * Change the duration of a stream whose timestamps are multiplied or divided by a constant.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function retime(array $stream, string $expression): array
    {
        $expression = str_replace(' ', '', $expression);

        return match (true) {
            (bool) preg_match('/\APTS\/(\d+(?:\.\d+)?)\z/', $expression, $match) => [
                ...$stream, 'duration' => $stream['duration'] / ((float) $match[1] ?: 1),
            ],
            (bool) preg_match('/\A(?:PTS\*(\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\*PTS)\z/', $expression, $match) => [
                ...$stream, 'duration' => $stream['duration'] * (float) ($match[1] ?: $match[2]),
            ],
            default => $stream,
        };
    }

    /**
     * Apply the sample rate and channel layout of an aformat filter.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function audioFormat(array $stream, array $options): array
    {
        $rate = static::number(explode('|', $options['sample_rates'] ?? $options['r'] ?? '')[0]);
        $channels = static::channels(explode('|', $options['channel_layouts'] ?? $options['cl'] ?? '')[0]);

        return [
            ...$stream,
            'sampleRate' => $rate === null ? $stream['sampleRate'] : (int) $rate,
            'channels' => $channels ?? $stream['channels'],
        ];
    }

    /**
     * Draw the audio as a single video frame of the requested size.
     *
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    protected static function visualize(array $stream, array $options): array
    {
        $size = $options['s'] ?? $options['size'] ?? '600x240';
        [$width, $height] = array_map(intval(...), explode('x', $size) + [1 => 240]);

        return [
            ...static::stream('video', $stream['duration'], $stream['index']),
            'codec' => 'png', 'width' => $width, 'height' => $height, 'frameRate' => 25.0,
        ];
    }

    /**
     * Get the number of channels of the given layout name, such as stereo or 5.1.
     */
    public static function channels(?string $layout): ?int
    {
        return match (true) {
            $layout === null || $layout === '' => null,
            ctype_digit($layout) => (int) $layout,
            (bool) preg_match('/\A(\d+)c\z/', $layout, $match) => (int) $match[1],
            str_contains($layout, '+') => count(explode('+', $layout)),
            default => [
                'mono' => 1, 'stereo' => 2, '2.1' => 3, '3.0' => 3, 'quad' => 4, '4.0' => 4, '5.0' => 5,
                '5.1' => 6, '6.1' => 7, '7.1' => 8,
            ][$layout] ?? null,
        };
    }

    /**
     * Get the value of a number or fraction, such as 30000/1001 or 1/2, or null when it is not one.
     */
    public static function number(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (preg_match('/\A([0-9.e+-]+)\/([0-9.e+-]+)\z/i', $value, $match)
            && is_numeric($match[1]) && is_numeric($match[2]) && (float) $match[2] !== 0.0) {
            return (float) $match[1] / (float) $match[2];
        }

        return is_numeric($value) ? (float) $value : null;
    }
}

<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use ProtoneMedia\LaravelFFMpeg\Execution\CommandCompiler;

/**
 * An FFmpeg command split into its global options, its inputs and its outputs.
 *
 * @internal
 */
class FakeCommand
{
    /**
     * The options that apply to the whole command instead of the next input or output.
     */
    protected const array GLOBAL_OPTIONS = [
        'filter_complex', 'lavfi', 'progress', 'loglevel', 'v', 'y', 'n', 'stdin', 'stats', 'hide_banner',
        'xerror', 'filter_threads', 'filter_complex_threads', 'init_hw_device', 'filter_hw_device',
    ];

    /**
     * Create a new fake command instance.
     *
     * @param  list<array{0: string, 1: string|null}>  $global
     * @param  list<array{path: string, options: list<array{0: string, 1: string|null}>}>  $inputs
     * @param  list<array{path: string, options: list<array{0: string, 1: string|null}>}>  $outputs
     */
    public function __construct(
        public readonly array $global,
        public readonly array $inputs,
        public readonly array $outputs,
    ) {}

    /**
     * Split the given command, reading the value of each option written as -/option from its file.
     */
    public static function parse(array $command, string $directory): self
    {
        $tokens = array_values(array_slice($command, 1));
        $global = [];
        $inputs = [];
        $outputs = [];
        $pending = [];

        for ($index = 0; $index < count($tokens); $index++) {
            if (! static::isOption($tokens[$index])) {
                $outputs[] = ['path' => $tokens[$index], 'options' => $pending];
                $pending = [];

                continue;
            }

            [$name, $value, $index] = static::option($tokens, $index, $directory);

            if ($name === 'i') {
                $inputs[] = ['path' => (string) $value, 'options' => $pending];
                $pending = [];
            } elseif (in_array(Str::chopStart($name, 'no'), self::GLOBAL_OPTIONS, true)) {
                $global[] = [$name, $value];
            } else {
                $pending[] = [$name, $value];
            }
        }

        return new self($global, $inputs, $outputs);
    }

    /**
     * Determine if the given token is an option rather than a file.
     */
    protected static function isOption(string $token): bool
    {
        return strlen($token) > 1 && $token[0] === '-';
    }

    /**
     * Get the name and value of the option at the given index, and the index of its last token.
     *
     * @return array{0: string, 1: string|null, 2: int}
     */
    protected static function option(array $tokens, int $index, string $directory): array
    {
        $name = substr($tokens[$index], 1);

        if (! CommandCompiler::takesValue(Str::before(ltrim($name, '/'), ':'))) {
            return [$name, null, $index];
        }

        $value = $tokens[$index + 1] ?? '';

        // FFmpeg reads the value of an option written as -/option from the file it names,
        // which the process runner uses for filter graphs that are too long for one argument.
        if (str_starts_with($name, '/')) {
            return [substr($name, 1), (new Filesystem)->get("{$directory}/{$value}"), $index + 1];
        }

        return [$name, $value, $index + 1];
    }

    /**
     * Get the absolute path of a command path, which is relative to the given working directory.
     */
    public static function path(string $path, string $directory): string
    {
        if ($path === '-' || str_starts_with($path, '/') || preg_match('/\A[a-z]:[\\\\\/]/i', $path)) {
            return $path;
        }

        return "{$directory}/{$path}";
    }

    /**
     * Get the value of the last of the given options, or an empty string for a flag.
     *
     * @param  list<array{0: string, 1: string|null}>  $options
     */
    public static function value(array $options, string ...$names): ?string
    {
        $found = null;

        foreach ($options as [$name, $value]) {
            if (in_array($name, $names, true)) {
                $found = $value ?? '';
            }
        }

        return $found;
    }

    /**
     * Get the value of the given option for one stream, from its most specific spelling.
     *
     * @param  list<array{0: string, 1: string|null}>  $options
     */
    public static function streamValue(array $options, string $option, string $type, int $track): ?string
    {
        $letter = $type[0];

        $names = match ($option) {
            'c' => ["c:{$letter}:{$track}", "codec:{$letter}:{$track}", "c:{$letter}", "codec:{$letter}",
                "{$letter}codec", 'c', 'codec'],
            'filter' => ["filter:{$letter}:{$track}", "filter:{$letter}", "{$letter}f", 'filter'],
            default => ["{$option}:{$letter}:{$track}", "{$option}:{$letter}", $option],
        };

        foreach ($names as $name) {
            $value = static::value($options, $name);

            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }
}

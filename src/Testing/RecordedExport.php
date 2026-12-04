<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

use InvalidArgumentException;
use ProtoneMedia\LaravelFFMpeg\Pipeline\Exportable;

/**
 * An export that the application saved or queued while FFMpeg was faked.
 */
class RecordedExport
{
    /**
     * Create a new recorded export instance.
     *
     * @param  object  $builder  The builder the application saved, such as a PendingHlsExport.
     * @param  list<string>  $paths  Every destination and published path of the export.
     * @param  list<array{disk: string|null, path: string}>  $inputs
     * @param  list<string>  $command  The redacted command, as inspect() returns it.
     * @param  list<string>  $variants  The names of the HLS variants or DASH representations.
     * @param  mixed  $result  The result the application received, or null for a queued export.
     */
    public function __construct(
        public readonly object $builder,
        public readonly ?string $disk,
        public readonly string $path,
        public readonly array $paths,
        public readonly array $inputs,
        public readonly array $command,
        public readonly bool $queued = false,
        public readonly ?string $connection = null,
        public readonly ?string $queue = null,
        public readonly bool $parallel = false,
        public readonly mixed $result = null,
        public readonly array $variants = [],
    ) {}

    /**
     * Get a copy of the record with the given result.
     *
     * @internal
     */
    public function withResult(mixed $result): self
    {
        return new self(
            builder: $this->builder,
            disk: $this->disk,
            path: $this->path,
            paths: $this->paths,
            inputs: $this->inputs,
            command: $this->command,
            queued: $this->queued,
            connection: $this->connection,
            queue: $this->queue,
            parallel: $this->parallel,
            result: $result,
            variants: $this->variants,
        );
    }

    /**
     * Determine if the builder is an instance of the given class.
     */
    public function is(string $class): bool
    {
        return $this->builder instanceof $class;
    }

    /**
     * Determine if the command has the given option, with the given value if one is given.
     */
    public function hasOption(string $option, string|int|float|null $value = null): bool
    {
        return static::commandHasOption($this->command, $option, $value);
    }

    /**
     * Determine if the command is the one the given builder compiles.
     */
    public function matches(Exportable $expected): bool
    {
        return $expected->inspect() === $this->command;
    }

    /**
     * Get the HLS variant or DASH representation with the given name.
     */
    public function variant(string $name): RecordedVariant
    {
        $index = array_search($name, $this->variants, true);

        if ($index === false) {
            throw new InvalidArgumentException("The export has no variant named [{$name}].");
        }

        $output = FakeCommand::parse($this->command, '')->outputs[$index];
        $tokens = [];

        foreach ($output['options'] as [$option, $value]) {
            array_push($tokens, "-{$option}", ...($value === null ? [] : [$value]));
        }

        return new RecordedVariant($name, $tokens);
    }

    /**
     * Determine if the given command tokens have the option, with the value if one is given.
     *
     * @internal
     */
    public static function commandHasOption(array $command, string $option, string|int|float|null $value): bool
    {
        return array_any(
            $command,
            fn (string $token, int $index): bool => $token === $option
                && ($value === null || ($command[$index + 1] ?? null) === (string) $value),
        );
    }
}

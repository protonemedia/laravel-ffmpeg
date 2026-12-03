<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

/**
 * One HLS variant or DASH representation of a recorded export, with the options of its own output.
 */
class RecordedVariant
{
    /**
     * Create a new recorded variant instance.
     *
     * @param  list<string>  $command  The options of the variant's output in the redacted command.
     */
    public function __construct(public readonly string $name, public readonly array $command) {}

    /**
     * Determine if the variant's output has the given option, with the given value if one is given.
     */
    public function hasOption(string $option, string|int|float|null $value = null): bool
    {
        return RecordedExport::commandHasOption($this->command, $option, $value);
    }
}

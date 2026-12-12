<?php

namespace ProtoneMedia\LaravelFFMpeg\Concerns;

/**
 * Forward the allowed global FFmpeg options to the pending export the builder holds in $export.
 *
 * @internal
 */
trait GlobalOptions
{
    /**
     * Add allowed global FFmpeg options to the command.
     */
    public function globalOptions(array $tokens): static
    {
        $this->export->globalOptions($tokens);

        return $this;
    }

    /**
     * Declare a named hardware device, opened at a path or derived from an earlier device.
     *
     * The filters use the device when requested, replacing any device they used before.
     */
    public function hardwareDevice(
        string $type,
        string $name,
        ?string $path = null,
        ?string $from = null,
        bool $filters = false,
    ): static {
        $this->export->hardwareDevice($type, $name, $path, $from, $filters);

        return $this;
    }
}

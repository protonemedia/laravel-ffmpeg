<?php

namespace ProtoneMedia\LaravelFFMpeg\Concerns;

use DateInterval;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use ProtoneMedia\LaravelFFMpeg\PendingQueuedExport;

/**
 * Forward running, inspecting, timing out, queueing and publishing to the pending export the builder holds in $export.
 *
 * @internal
 */
trait RunsExport
{
    /**
     * Create a pending queued export that runs the builder on a queue worker.
     */
    public function queued(
        ?string $connection = null,
        ?string $queue = null,
        DateTimeInterface|DateInterval|int|null $delay = null,
        bool $parallel = false,
    ): PendingQueuedExport {
        return $this->export->queued($connection, $queue, $delay, $parallel);
    }

    /**
     * Set the total time budget of the execution in seconds.
     *
     * Passing null restores the configured process limits.
     */
    public function timeout(?float $seconds): static
    {
        $this->export->timeout($seconds);

        return $this;
    }

    /**
     * Set how many seconds a process may run without output.
     */
    public function idleTimeout(?float $seconds): static
    {
        $this->export->idleTimeout($seconds);

        return $this;
    }

    /**
     * Cancel the execution when the given callback returns true.
     *
     * Queue workers use this for batch cancellation, independent of the user's progress callback.
     *
     * @internal
     */
    public function cancelWhen(callable $callback): static
    {
        $this->export->cancelWhen($callback);

        return $this;
    }

    /**
     * Interrupt the execution with the given signal, so it fails at its next check.
     *
     * Terminating also stops the running process and deletes the workspace before returning.
     *
     * @internal
     */
    public function interrupt(int $signal, bool $terminate = false): void
    {
        $this->export->interrupt($signal, $terminate);
    }

    /**
     * Register a callback that receives the progress of the execution.
     */
    public function onProgress(callable $callback): static
    {
        $this->export->onProgress($callback);

        return $this;
    }

    /**
     * Get the redacted command without creating files or running processes.
     */
    public function inspect(): array
    {
        return $this->export->inspect();
    }

    /**
     * Get the inputs, the destinations and the redacted command of the export for the testing fake.
     *
     * @internal
     */
    public function describe(?string $path): array
    {
        return $this->export->describe($path);
    }

    /**
     * Set the disk the output is published to.
     */
    public function toDisk(string|Filesystem $disk, array $options = []): static
    {
        $this->export->toDisk($disk, $options);

        return $this;
    }

    /**
     * Set the visibility of the published output.
     */
    public function visibility(string $visibility): static
    {
        $this->export->visibility($visibility);

        return $this;
    }
}

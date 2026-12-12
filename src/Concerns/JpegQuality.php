<?php

namespace ProtoneMedia\LaravelFFMpeg\Concerns;

use InvalidArgumentException;
use ProtoneMedia\LaravelFFMpeg\ExportOutput;

/**
 * Configure the JPEG quality of the images the builder writes through the pending export it holds in $export.
 *
 * @internal
 */
trait JpegQuality
{
    /**
     * The JPEG quality scale of the images, where 1 keeps the most detail and 31 the least.
     */
    protected ?int $quality = null;

    /**
     * Set the JPEG quality scale of the images, where 1 keeps the most detail and 31 the least.
     */
    public function quality(int $quality): static
    {
        $this->export->assertOutputMutable();

        if ($quality < 1 || $quality > 31) {
            throw new InvalidArgumentException("The JPEG quality [{$quality}] must be between 1 and 31.");
        }

        $this->quality = $quality;

        return $this;
    }

    /**
     * Get the encoder options that apply the JPEG quality to the given output.
     */
    protected function qualityOptions(ExportOutput $output): array
    {
        if ($this->quality === null) {
            return [];
        }

        if (($output->outputConfiguration()['video']['codec'] ?? null) !== 'mjpeg') {
            throw new InvalidArgumentException('Only JPEG images accept a quality, because PNG images are lossless.');
        }

        return ['-q:v', (string) $this->quality];
    }
}

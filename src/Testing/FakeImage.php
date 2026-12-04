<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing;

/**
 * Writes small, decodable gray images of any size without an image extension.
 *
 * @internal
 */
class FakeImage
{
    /**
     * Get a gray PNG image of the given size.
     */
    public static function png(int $width, int $height): string
    {
        $rows = str_repeat("\0".str_repeat("\x80\x80\x80", $width), $height);

        return "\x89PNG\r\n\x1a\n"
            .static::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .static::chunk('IDAT', gzcompress($rows, 1))
            .static::chunk('IEND', '');
    }

    /**
     * Get a PNG chunk with its length and checksum.
     */
    protected static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /**
     * Get a gray baseline JPEG image of the given size.
     */
    public static function jpeg(int $width, int $height): string
    {
        // Every 8x8 block of a flat gray image only has a zero DC difference and an end
        // of block, so a Huffman table with a single one-bit code per class encodes the
        // whole scan as two zero bits per block, padded with one bits to a full byte.
        $bits = 2 * (int) ceil($width / 8) * (int) ceil($height / 8);
        $scan = str_repeat("\0", intdiv($bits, 8)).($bits % 8 === 0 ? '' : chr((1 << (8 - $bits % 8)) - 1));
        $table = "\x01".str_repeat("\0", 15)."\0";

        return "\xFF\xD8"
            .static::segment("\xDB", "\0".str_repeat("\x01", 64))
            .static::segment("\xC0", pack('CnnC', 8, $height, $width, 1)."\x01\x11\x00")
            .static::segment("\xC4", "\x00".$table)
            .static::segment("\xC4", "\x10".$table)
            .static::segment("\xDA", "\x01\x01\x00\x00\x3F\x00")
            .$scan
            ."\xFF\xD9";
    }

    /**
     * Get a JPEG marker segment with its length.
     */
    protected static function segment(string $marker, string $data): string
    {
        return "\xFF".$marker.pack('n', strlen($data) + 2).$data;
    }
}

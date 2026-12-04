<?php

namespace ProtoneMedia\LaravelFFMpeg\Testing\Concerns;

use Illuminate\Support\Arr;
use ProtoneMedia\LaravelFFMpeg\Progress;
use ProtoneMedia\LaravelFFMpeg\Testing\FakeCommand;
use ProtoneMedia\LaravelFFMpeg\Testing\FakeFilters;

/**
 * Answers FFprobe commands with the metadata of their input, and probe queries with its packets and frames.
 *
 * @internal
 */
trait AnswersProbes
{
    /**
     * The FFprobe options that take no value.
     */
    protected const array PROBE_FLAGS = [
        'show_format', 'show_streams', 'show_chapters', 'show_packets', 'show_frames', 'count_frames',
        'count_packets', 'hide_banner', 'show_programs', 'show_error',
    ];

    /**
     * The section of each list in the FFprobe output, as the -show_entries option names it.
     */
    protected const array SECTIONS = [
        'streams' => 'stream', 'packets' => 'packet', 'frames' => 'frame', 'chapters' => 'chapter',
    ];

    /**
     * Answer an FFprobe command with the metadata of its input.
     *
     * @return array{exitCode: int, output: string, diagnostics: string, progress: list<float>}
     */
    protected function probe(): array
    {
        $options = $this->probeOptions();
        $media = $this->media((string) $this->command[array_key_last($this->command)], $options);

        if ($media->failure !== null && $media->failure['phase'] === Progress::PROBING) {
            return $this->fail($media);
        }

        $metadata = $this->selectStreams($media->metadata, FakeCommand::value($options, 'select_streams'));
        $entries = FakeCommand::value($options, 'show_entries');

        if (FakeCommand::value($options, 'read_intervals') !== null) {
            $metadata = $this->query($metadata, $options);
        }

        if ($entries !== null) {
            $metadata = $this->entries($metadata, $entries, array_column($options, 0));
        }

        return $this->result(0, json_encode($metadata, JSON_THROW_ON_ERROR));
    }

    /**
     * Get the options of the FFprobe command, which precede its input.
     *
     * @return list<array{0: string, 1: string|null}>
     */
    protected function probeOptions(): array
    {
        $options = [];

        for ($index = 1; $index < count($this->command) - 1; $index++) {
            $name = ltrim($this->command[$index], '-');

            if (in_array($name, self::PROBE_FLAGS, true)) {
                $options[] = [$name, null];

                continue;
            }

            $index++;

            $options[] = [$name, $this->command[$index] ?? null];
        }

        return $options;
    }

    /**
     * Keep only the streams of the metadata that match the given stream specifier, if any.
     */
    protected function selectStreams(array $metadata, ?string $specifier): array
    {
        if ($specifier === null) {
            return $metadata;
        }

        $selected = array_column(FakeFilters::select($this->simulate($metadata), $specifier), 'index');

        $metadata['streams'] = collect($metadata['streams'])
            ->filter(fn (array $stream): bool => in_array($stream['index'], $selected, true))
            ->values()
            ->all();

        return $metadata;
    }

    /**
     * Answer a probe query with the streams and the packets or frames within its read interval.
     */
    protected function query(array $metadata, array $options): array
    {
        $flags = array_column($options, 0);
        [$start, $end] = explode('%+', (string) FakeCommand::value($options, 'read_intervals')) + [1 => ''];
        $limit = str_starts_with($end, '#') ? (int) substr($end, 1) : null;
        $until = $limit === null ? (float) $start + (float) $end : INF;
        $keyframes = FakeCommand::value($options, 'skip_frame') === 'nokey';
        $data = ['streams' => []];
        $rows = ['packets' => [], 'frames' => []];

        foreach ($this->simulate($metadata) as $position => $stream) {
            $times = $this->packetTimes($stream, (float) $start, $until, $limit);
            $row = $metadata['streams'][$position];

            // Skipping every frame but the keyframes only changes what FFprobe decodes, so
            // the frames and their count shrink while the demuxed packets stay the same.
            $frames = $this->packets($stream, $times, $keyframes);

            if (in_array('count_frames', $flags, true)) {
                $row['nb_read_frames'] = (string) count($frames);
            }

            if (in_array('count_packets', $flags, true)) {
                $row['nb_read_packets'] = (string) count($times);
            }

            $data['streams'][] = $row;

            array_push($rows['packets'], ...$this->packets($stream, $times, false));
            array_push($rows['frames'], ...$frames);
        }

        foreach (['show_packets' => 'packets', 'show_frames' => 'frames'] as $flag => $section) {
            if (in_array($flag, $flags, true)) {
                $data[$section] = $rows[$section];
            }
        }

        foreach (['show_format' => 'format', 'show_chapters' => 'chapters'] as $flag => $section) {
            if (in_array($flag, $flags, true)) {
                $data[$section] = $metadata[$section] ?? [];
            }
        }

        return $data;
    }

    /**
     * Keep only the fields that the -show_entries option selects from each section, as FFprobe does.
     *
     * @param  list<string>  $flags  The names of the options of the command.
     */
    protected function entries(array $metadata, string $entries, array $flags): array
    {
        $fields = [];

        foreach (explode(':', $entries) as $entry) {
            [$section, $names] = explode('=', $entry, 2) + [1 => null];

            $fields[$section] = $names === null ? null : explode(',', $names);
        }

        foreach (self::SECTIONS as $key => $section) {
            $shown = in_array("show_{$key}", $flags, true);

            foreach ($metadata[$key] ?? [] as $index => $row) {
                $metadata[$key][$index] = $this->selectFields($row, $section, $fields, $shown);
            }
        }

        if (isset($metadata['format'])) {
            $shown = in_array('show_format', $flags, true);

            $metadata['format'] = $this->selectFields($metadata['format'], 'format', $fields, $shown);
        }

        return $metadata;
    }

    /**
     * Keep only the selected fields of one row of a section, and of its tags and dispositions.
     *
     * A section the command also shows in full keeps its tags and dispositions unless the entries select them.
     *
     * @param  array<string, list<string>|null>  $fields
     */
    protected function selectFields(array $row, string $section, array $fields, bool $shown): array
    {
        $selected = $fields[$section] ?? null;

        if ($selected !== null) {
            $row = Arr::only($row, $shown ? [...$selected, 'tags', 'disposition'] : $selected);
        }

        foreach (['tags', 'disposition'] as $part) {
            $names = $fields["{$section}_{$part}"] ?? null;

            if ($names !== null && isset($row[$part])) {
                $row[$part] = Arr::only($row[$part], $names);
            }
        }

        return $row;
    }

    /**
     * Get the start time of every packet of the stream within the read interval.
     *
     * @param  array<string, mixed>  $stream
     * @return list<float>
     */
    protected function packetTimes(array $stream, float $start, float $until, ?int $limit): array
    {
        $end = min($until, $stream['duration'] ?? 10);
        $times = [];

        for ($time = $start; $time < $end - 1e-9; $time += $this->packetDuration($stream)) {
            if ($limit !== null && count($times) >= $limit) {
                break;
            }

            $times[] = $time;
        }

        return $times;
    }

    /**
     * Get the duration of one packet of the stream: one frame of video, or 1024 samples of audio.
     *
     * @param  array<string, mixed>  $stream
     */
    protected function packetDuration(array $stream): float
    {
        if ($stream['type'] === 'audio') {
            return 1024 / ($stream['sampleRate'] ?: 48000);
        }

        return 1 / ($stream['frameRate'] ?: 25);
    }

    /**
     * Get the packet rows of the stream at the given times, with a video keyframe every two seconds.
     *
     * @param  array<string, mixed>  $stream
     * @param  list<float>  $times
     * @return list<array<string, mixed>>
     */
    protected function packets(array $stream, array $times, bool $keyframes): array
    {
        $interval = max(1, (int) round(2 / $this->packetDuration($stream)));
        $packets = [];

        foreach ($times as $index => $time) {
            $key = $stream['type'] !== 'video' || $index % $interval === 0;

            if ($keyframes && ! $key) {
                continue;
            }

            $packets[] = [
                'stream_index' => $stream['index'],
                'pts_time' => sprintf('%.6F', $time),
                'duration_time' => sprintf('%.6F', $this->packetDuration($stream)),
                'key_frame' => (int) $key,
                'flags' => $key ? 'K__' : '___',
            ];
        }

        return $packets;
    }
}

# Laravel FFmpeg

[![Latest Version on Packagist](https://img.shields.io/packagist/v/pbmedia/laravel-ffmpeg.svg?style=flat-square)](https://packagist.org/packages/pbmedia/laravel-ffmpeg)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Tests](https://github.com/protonemedia/laravel-ffmpeg/actions/workflows/run-tests.yml/badge.svg?branch=main&event=push)](https://github.com/protonemedia/laravel-ffmpeg/actions/workflows/run-tests.yml?query=branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/pbmedia/laravel-ffmpeg.svg?style=flat-square)](https://packagist.org/packages/pbmedia/laravel-ffmpeg)

Laravel FFmpeg provides a fluent API for encoding video, processing audio, and publishing adaptive streams. It is built on Laravel's Process, Storage, Http, and Queue features, so it works with your existing disks and queue connections:

```php
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;

$result = FFMpeg::open('lessons/original.mp4')
    ->export()
    ->resize(width: 1280)
    ->video('libx264', crf: 23)
    ->audio('aac', bitrate: '128k')
    ->save('lessons/720p.mp4');
```

You may run an export immediately or [dispatch it to a queue](https://protone.media/open-source-docs/laravel-ffmpeg/running-exports/queue-conversions), and each completed export lists its generated files, including playlists, segments, and keys.

> [!IMPORTANT]
> Version 9 replaces PHP-FFMpeg and removes its format and filter objects, so consult the [upgrade guide](UPGRADE.md) when upgrading from version 8. The version 8 documentation lives on the [8.x branch](https://github.com/protonemedia/laravel-ffmpeg/tree/8.x).

## Documentation

The [documentation](https://protone.media/open-source-docs/laravel-ffmpeg) covers encoding, transforms, streaming, queued exports, and testing your application. Each example has a **Laravel PHP** tab, next to tabs for [FFmpeg for Laravel Rust](https://github.com/protonemedia/laravel-rust-ffmpeg) and [FFmpeg for Laravel Go](https://github.com/protonemedia/laravel-go-ffmpeg).

<a name="installation"></a>
## Installation

Laravel FFmpeg requires PHP 8.4 or later, Laravel 13.44.1 or later, and matching FFmpeg and FFprobe binaries of release 9.0 or later. Applications on Laravel 9 to 12 may use [version 8](https://github.com/protonemedia/laravel-ffmpeg/tree/8.x) instead. You may install the package using Composer:

```bash
composer require pbmedia/laravel-ffmpeg
```

<a name="sponsor-us"></a>
## Support Laravel FFmpeg

[<img src="https://inertiaui.com/visit-card.jpg" alt="Inertia UI: The parts every serious Inertia app needs, already built." />](https://inertiaui.com/?utm_source=github&utm_campaign=laravel-ffmpeg)

Laravel FFmpeg is free and open source. To support its development, check out [Inertia UI](https://inertiaui.com/?utm_source=github&utm_campaign=laravel-ffmpeg), a set of Laravel-first components for Inertia.js apps with Vue 3 and React 19. Inertia Table and Inertia Forms are premium packages, and Inertia Modal and Inertia Notifications are free:

- [Inertia Table](https://inertiaui.com/inertia-table?utm_source=github&utm_campaign=laravel-ffmpeg) defines the query, sorting, filters, exports, saved views, and bulk actions of a table in one PHP class.
- [Inertia Forms](https://inertiaui.com/inertia-forms?utm_source=github&utm_campaign=laravel-ffmpeg) builds forms with over 30 field types, validation, uploads, model binding, and wizards from one PHP class.
- [Inertia Modal](https://inertiaui.com/inertia-modal/docs/introduction?utm_source=github&utm_campaign=laravel-ffmpeg) opens any route in a modal or slideover without changes to your routes or controllers.
- [Inertia Notifications](https://inertiaui.com/inertia-notifications?utm_source=github&utm_campaign=laravel-ffmpeg) adds toasts, a notification inbox, and preferences that users set themselves.

You may also sponsor the development through [GitHub Sponsors](https://github.com/sponsors/pascalbaljet).

## Contributing and Security

See [CONTRIBUTING](CONTRIBUTING.md) and [CHANGELOG](CHANGELOG.md). Report security issues to code@protone.media, not the public issue tracker.

## Credits

- [Pascal Baljet](https://github.com/pascalbaljet)
- [All contributors](../../contributors)

## License

The [MIT license](LICENSE.md).

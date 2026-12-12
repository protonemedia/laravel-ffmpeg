// Package bootstrap configures the application the documentation examples run in.
package bootstrap

import (
	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	laravel "go.laravel.com"
)

// Options returns the application's options with the FFmpeg package installed.
func Options() laravel.Options {
	return laravel.Options{
		Packages: []laravel.Package{ffmpeg.New()},
	}
}

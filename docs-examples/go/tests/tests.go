// Package tests builds the application for the test examples in the docs.
package tests

import (
	"testing"

	"go.laravel.com/laraveltest"

	"app/bootstrap"
)

func New(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	return laraveltest.New(t, bootstrap.Options(), with...)
}

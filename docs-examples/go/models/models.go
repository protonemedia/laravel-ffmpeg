// Package models holds the models that the docs examples query.
package models

import (
	"context"
	"time"

	ffmpeg "github.com/protonemedia/laravel-go-ffmpeg"
	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/web"
)

type User struct {
	ID        int64     `json:"id"`
	Name      string    `json:"name"`
	Email     string    `json:"email"`
	Password  string    `json:"-"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`
}

type Lesson struct {
	ID          int64                           `json:"id"`
	OwnerID     int64                           `json:"owner_id"`
	HLSPlayback *db.JSON[*ffmpeg.DiskInventory] `json:"-" db:"hls_playback"`
	CreatedAt   time.Time                       `json:"created_at"`
	UpdatedAt   time.Time                       `json:"updated_at"`
}

func (l Lesson) AuthorizePlayback(r *web.Request) error {
	return auth.Authorize(r, func(_ context.Context, user *User) error {
		return auth.Allow(user.ID == l.OwnerID)
	})
}

func (l Lesson) PlaybackInventory() *ffmpeg.DiskInventory {
	if l.HLSPlayback == nil {
		return nil
	}

	return l.HLSPlayback.V
}

// Package jobs holds the application jobs that the docs examples dispatch.
package jobs

import "context"

// NotifyLessonReady tells the lesson's owner that its media is ready.
type NotifyLessonReady struct {
	LessonID int64 `json:"lesson_id"`
}

func (NotifyLessonReady) Handle(context.Context) error { return nil }

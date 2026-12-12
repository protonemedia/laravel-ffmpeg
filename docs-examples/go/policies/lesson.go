// Package policies holds the abilities that the docs examples check.
package policies

import (
	"context"

	"go.laravel.com/auth"

	"app/models"
)

func ViewLesson(lesson *models.Lesson) auth.Ability[models.User] {
	return func(_ context.Context, user *models.User) error {
		return auth.Allow(user.ID == lesson.OwnerID)
	}
}

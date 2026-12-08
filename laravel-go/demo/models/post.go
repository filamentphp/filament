package models

import (
	"context"
	"time"

	"go.laravel.com/auth"
)

type Post struct {
	ID        int64     `json:"id"`
	UserID    int64     `json:"user_id"`
	Title     string    `json:"title"`
	Body      *string   `json:"body"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`

	User  *User      `json:"user,omitzero" model:"belongs_to"`
	Notes []PostNote `json:"notes,omitzero" model:"has_many"`
}

func UpdatePost(post *Post) auth.Ability[User] {
	return func(_ context.Context, user *User) error {
		return auth.Allow(user.ID == post.UserID)
	}
}

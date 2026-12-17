package seeders

import (
	"context"

	laravel "go.laravel.com"

	"app/database/factories"
	"app/models"
)

var All = []laravel.Seeder{
	{Name: "admin", Run: admin, WithoutEvents: true},
	{Name: "database", Run: database, WithoutEvents: true},
}

func database(ctx context.Context) error {
	user, err := factories.User.Create(ctx, func(user *models.User) {
		user.Name = "Test User"
		user.Email = "test@example.com"
	})
	if err != nil {
		return err
	}

	otherUser, err := factories.User.Create(ctx, func(user *models.User) {
		user.Name = "Other Author"
		user.Email = "author@example.com"
	})
	if err != nil {
		return err
	}

	for _, example := range []struct {
		author models.User
		title  string
	}{
		{user, "Welcome to the journal"},
		{otherUser, "Notes from another author"},
	} {
		if _, err := factories.Post.For("user", example.author).Create(ctx, func(post *models.Post) {
			post.Title = example.title
		}); err != nil {
			return err
		}
	}

	return nil
}

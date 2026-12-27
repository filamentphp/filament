package factories

import (
	"go.laravel.com/factory"

	"app/models"
)

var User = factory.New(func(fake *factory.Faker) models.User {
	return models.User{
		Name:            fake.Name(),
		Email:           fake.Unique().Email(),
		EmailVerifiedAt: new(fake.Now()),
		Password:        fake.Password(),
	}
})

func Admin(_ *factory.Faker, user *models.User) {
	user.IsAdmin = true
}

func Unverified(_ *factory.Faker, user *models.User) {
	user.EmailVerifiedAt = nil
}

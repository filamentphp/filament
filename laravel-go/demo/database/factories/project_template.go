package factories

import (
	"go.laravel.com/factory"

	"app/models"
)

var ProjectTemplate = factory.New(func(fake *factory.Faker) models.ProjectTemplate {
	return models.ProjectTemplate{Name: fake.Sentence()}
})

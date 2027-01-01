package models

import "github.com/filamentphp/filament-laravel-go"

type ProjectAttribute string

const (
	ProjectName      ProjectAttribute = "name"
	ProjectCreatedAt ProjectAttribute = "created_at"
)

var ProjectAttributes = []filament.HasAttribute{ProjectName, ProjectCreatedAt}

func (a ProjectAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Sortable(true)
}

type CountryAttribute string

const (
	CountryName   CountryAttribute = "name"
	CountryRegion CountryAttribute = "region"
)

var CountryAttributes = []filament.HasAttribute{CountryName, CountryRegion}

func (a CountryAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a))
}

type UserAttribute string

const UserEmailVerifiedAt UserAttribute = "email_verified_at"

func (a UserAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a))
}

package workspace

import "github.com/filamentphp/filament-laravel-go"

type CountryAttribute string

const (
	CountryName   CountryAttribute = "name"
	CountryRegion CountryAttribute = "region"
)

var CountryAttributes = []filament.HasAttribute{CountryName, CountryRegion}

func (a CountryAttribute) Attribute() *filament.Attribute {
	return filament.NewAttribute(string(a)).Sortable(a == CountryName)
}

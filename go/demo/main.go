package main

import (
	laravel "go.laravel.com"

	"app/bootstrap"

	// Builds the demo against the local Filament module until the demo uses it.
	_ "github.com/filamentphp/filament-go"
)

func main() {
	laravel.Run(bootstrap.Options())
}

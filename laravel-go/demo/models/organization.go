package models

import (
	"time"

	"github.com/filamentphp/filament-laravel-go"
)

type Organization struct {
	ID        int64     `json:"id"`
	UserID    int64     `json:"user_id"`
	Name      string    `json:"name" db:",default"`
	Slug      string    `json:"slug"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`

	User *User `json:"user,omitzero" model:"belongs_to"`
}

var _ filament.HasCurrentTenantLabel = Organization{}

func (Organization) GetCurrentTenantLabel() string {
	return "Workspace"
}

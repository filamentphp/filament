package models

import (
	"time"

	"go.laravel.com/db"
)

type Project struct {
	ID             int64              `json:"id"`
	OrganizationID *int64             `json:"organization_id"`
	Owner          string             `json:"owner"`
	Name           string             `json:"name"`
	FollowUp       string             `json:"follow_up" db:",default"`
	Labels         *db.JSON[[]string] `json:"labels"`
	CreatedAt      time.Time          `json:"created_at"`
	UpdatedAt      time.Time          `json:"updated_at"`

	Organization *Organization     `json:"organization,omitzero" model:"belongs_to"`
	Tasks        []Task            `json:"tasks,omitzero" model:"has_many"`
	Templates    []ProjectTemplate `json:"templates,omitzero" model:"belongs_to_many"`
	Brief        *ProjectBrief     `json:"brief,omitzero" model:"has_one"`
}

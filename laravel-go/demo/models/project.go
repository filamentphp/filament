package models

import "time"

type Project struct {
	ID        int64     `json:"id"`
	Owner     string    `json:"owner"`
	Name      string    `json:"name"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`

	Tasks []Task        `json:"tasks,omitzero" model:"has_many"`
	Brief *ProjectBrief `json:"brief,omitzero" model:"has_one"`
}

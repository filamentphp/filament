package models

import "time"

type ProjectBrief struct {
	ID        int64     `json:"id"`
	ProjectID int64     `json:"project_id"`
	Summary   string    `json:"summary"`
	IsLocked  bool      `json:"is_locked"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`
}

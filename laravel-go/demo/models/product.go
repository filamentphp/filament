package models

import (
	"time"

	"go.laravel.com/date"
)

type Product struct {
	ID          int64      `json:"id"`
	Name        string     `json:"name"`
	Price       float64    `json:"price"`
	Stock       int64      `json:"stock"`
	PublishedAt *date.Date `json:"published_at"`
	IsFeatured  *bool      `json:"is_featured"`
	CreatedAt   time.Time  `json:"created_at"`
	UpdatedAt   time.Time  `json:"updated_at"`
}

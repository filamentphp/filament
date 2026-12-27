package billing

import "time"

// Invoice is an amount a customer owes.
type Invoice struct {
	ID       int64  `json:"id"`
	Customer string `json:"customer"`
	// Amount is in minor units, such as pence.
	Amount    int64     `json:"amount"`
	Currency  string    `json:"currency"`
	CreatedAt time.Time `json:"created_at"`
	UpdatedAt time.Time `json:"updated_at"`
}

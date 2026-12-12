package models

type PostNote struct {
	ID       int64  `json:"id"`
	PostID   int64  `json:"post_id"`
	Body     string `json:"body"`
	Position int64  `json:"position"`
}

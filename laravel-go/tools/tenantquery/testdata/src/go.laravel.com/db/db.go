package db

type Query struct{}
type DB struct{}

func Table(string) *Query            { return nil }
func TableSub(*Query, string) *Query { return nil }
func Select[T any](string)           {}
func (*DB) Select[T any](string)     {}
func (*Query) Select(string)         {}
func TableName(string) string        { return "" }

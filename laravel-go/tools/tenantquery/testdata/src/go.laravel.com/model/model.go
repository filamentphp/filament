package model

type Builder[T any] struct{}

func Query[T any]() *Builder[T]                           { return nil }
func Related[R, T any](*T, string) *Builder[R]            { return nil }
func Find[T any](int) T                                   { return *new(T) }
func (*Builder[T]) Find(int) T                            { return *new(T) }
func (*Builder[T]) Exists() bool                          { return false }
func (*Builder[T]) With(string)                           {}
func (*Builder[T]) WithQuery[R any](string)               {}
func (*Builder[T]) Has(string)                            {}
func (*Builder[T]) OrWhereRelationEq(string, string, any) {}
func (*Builder[T]) OrderByCount(string)                   {}
func (*Builder[T]) Delete()                               {}
func Create[T any](*T)                                    {}
func Update[T any](*T)                                    {}
func Delete[T any](*T)                                    {}
func FromRouteBy[T any]()                                 {}
func FirstOrCreate[T any]()                               {}
func LoadManyMissing[T any]([]T)                          {}
func Unique[T any]()                                      {}
func Exists[T any]()                                      {}
func Keys[T any]([]T)                                     {}

package models

import (
	"context"
	"errors"
	"strconv"
	"time"

	"github.com/filamentphp/filament-laravel-go"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
)

type Post struct {
	ID       int64         `json:"id"`
	UserID   int64         `json:"user_id"`
	AuthorID *int64        `json:"author_id"`
	Author   *User         `model:"belongs_to"`
	Title    string        `json:"title"`
	Body     *string       `json:"body"`
	Metadata *PostMetadata `model:"has_one,foreign_key=post_id"`
	Comments []Comment     `model:"has_many,foreign_key=post_id"`
	Notes    []PostNote    `model:"has_many,foreign_key=post_id"`
}

type PostMetadata struct {
	ID      int64
	PostID  int64
	Summary string
}

type Comment struct {
	ID       int64
	PostID   int64
	Body     string
	Position int64
}

type PostNote struct {
	ID     int64
	PostID int64
	Body   string
}

type Order struct {
	ID            int64
	Total         int64
	Status        string
	Country       string
	City          string
	Reference     string
	OrderProducts []OrderProduct `model:"has_many,foreign_key=order_id"`
}

type OrderProduct struct {
	ID        int64
	OrderID   int64
	ProductID int64
	Quantity  int64
}

type Organization struct {
	ID   int64
	Slug string
}

type Project struct {
	ID             int64
	Name           string
	Status         string
	CreatedAt      time.Time
	Brief          *ProjectBrief `model:"has_one"`
	Owner          string
	OrganizationID int64
	Organization   *Organization `model:"belongs_to"`
	SponsorID      int64
	Sponsor        *Organization `model:"belongs_to"`
	Tasks          []Task        `model:"has_many"`
	OwnerID        int64
	Members        []Membership `model:"belongs_to_many"`
}

type Membership struct {
	User
	Join struct {
		Role string
	} `model:"join"`
}

type ProjectBrief struct {
	ID        int64
	ProjectID int64
	Summary   string
}

type Task struct {
	ID             int64
	ProjectID      int64
	OrganizationID int64
	Organization   *Organization `model:"belongs_to"`
}

type Course struct {
	ID      int64
	Name    string
	Lessons []Lesson `model:"has_many"`
	Units   []Lesson `model:"has_many,foreign_key=course_id"`
}

type Lesson struct {
	ID       int64
	CourseID int64
	Title    string
	Course   *Course `model:"belongs_to"`
	Syllabus *Course `model:"belongs_to,foreign_key=course_id"`
}

type ProjectTemplate struct {
	ID   int64
	Name string
}

type User struct {
	ID              int64
	Name            string
	Email           string
	EmailVerifiedAt *time.Time
	IsAdmin         bool
	PrefersDark     bool
	Password        string
	RememberToken   *string
	TwoFactor       *crypt.Encrypted[auth.TwoFactorCredentials] `json:"-"`
	Roles           []Role                                      `model:"belongs_to_many"`
}

type Role struct {
	ID         int64
	Name       string
	Summary    string
	Assignable bool
	Active     bool
}

var _ auth.MustVerifyEmail = User{}
var _ auth.TwoFactorAuthenticatable = User{}

func (u User) TwoFactorAccount() string { return u.Email }

func (u User) TwoFactorCredentials() *auth.TwoFactorCredentials {
	if u.TwoFactor == nil {
		return nil
	}

	return &u.TwoFactor.Value
}

func (u User) AuthIdentifier() string {
	return strconv.FormatInt(u.ID, 10)
}

func (u User) AuthPassword() string {
	return u.Password
}

func (u User) AuthRememberToken() string {
	if u.RememberToken == nil {
		return ""
	}

	return *u.RememberToken
}

func (u User) HasVerifiedEmail() bool {
	return u.EmailVerifiedAt != nil
}

func (u User) EmailForVerification() string {
	return u.Email
}

// These compile-only application contracts deny access rather than pretending
// that example compilation establishes an application's authorization policy.
func (*User) GetTenants(context.Context, *filament.Panel) ([]Organization, error) {
	return nil, errors.New("application membership required")
}

func (*User) CanAccessTenant(context.Context, *Organization) (bool, error) {
	return false, errors.New("application membership required")
}

func CurrentUser(*filament.Context) *User {
	return &User{}
}

func AuthorizePost(*filament.Context, filament.PersistenceOperation) error {
	return errors.New("application policy required")
}

func AuthorizeComment(*filament.Context, filament.PersistenceOperation) error {
	return errors.New("application policy required")
}

func UpdatePost(*Post) auth.Ability[User] {
	return func(context.Context, *User) error {
		return errors.New("application policy required")
	}
}

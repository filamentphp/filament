package filament

import (
	"crypto/sha256"
	"errors"
	"fmt"
	"reflect"
	"strings"

	"go.laravel.com/auth"
	"go.laravel.com/db"
	"go.laravel.com/model"

	"github.com/filamentphp/filament-laravel-go/internal/audience"
	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
)

// CollaborationParticipant is internal to Filament components. It reloads and
// checks a participant. A missing check admits nobody.
func (c *Context) CollaborationParticipant[U auth.Authenticatable](identity string, authorize func(*Context, *U) error) (*U, error) {
	if authorize == nil {
		return nil, nil
	}
	_, id, ok := strings.Cut(identity, ":")
	if !ok || id == "" {
		return nil, nil
	}
	query, err := c.NewQuery[U]()
	if err != nil {
		return nil, err
	}
	user, err := query.Find(c, id)
	if db.IsNotFound(err) {
		return nil, nil
	}
	if err != nil || audience.Identity(user) != identity {
		return nil, err
	}
	if allowed, err := c.AllowsParticipant(&user); err != nil || !allowed {
		return nil, err
	}
	if err := authorize(c.Clone(), &user); err != nil {
		if _, denied := errors.AsType[*auth.Denial](err); denied {
			return nil, nil
		}

		return nil, err
	}

	return &user, nil
}

// CollaborationScope identifies the page or model in the current panel and tenant.
// An empty scope means there is no shared target.
func (c *Context) CollaborationScope(forRecord bool, name string) (string, error) {
	parts, err := c.collaborationParts(name)
	if err != nil || parts == nil {
		return "", err
	}
	if forRecord {
		record := reflect.Indirect(reflect.ValueOf(c.subjectInstance()))
		if !record.IsValid() {
			return "", nil
		}
		field, err := model.KeyField(record.Type())
		if err != nil {
			return "", nil
		}
		key, err := record.FieldByIndexErr(field.Index)
		if err != nil || key.IsZero() {
			return "", nil
		}
		id, err := keys.Identity(key.Interface())
		if err != nil {
			return "", err
		}
		identity, err := subjects.ModelIdentity(c, record.Type(), id)
		if err != nil {
			return "", err
		}
		parts = append(parts, identity...)
	} else {
		parts = append(parts, "page", memoOf(c).page.slug)
	}

	return fmt.Sprintf("%x", sha256.Sum256(fmt.Appendf(nil, "%q", parts))), nil
}

// CollaborationDirectory is internal to Filament components. It identifies the
// current panel and verified tenant across pages.
func (c *Context) CollaborationDirectory() (string, error) {
	parts, err := c.collaborationParts("")
	if err != nil || parts == nil {
		return "", err
	}

	return fmt.Sprintf("%x", sha256.Sum256(fmt.Appendf(nil, "%q", parts))), nil
}

func (c *Context) collaborationParts(name string) ([]string, error) {
	memo := memoOf(c)
	if memo == nil || memo.page == nil || memo.panel == nil {
		return nil, nil
	}
	parts := []string{memo.panel.id, name}
	if memo.panel.HasTenancy() {
		tenant, ok := c.Value(tenantKey{}).(*identifiedTenant)
		if !ok || tenant.panel != memo.panel {
			return nil, nil
		}
		id, err := keys.Identity(tenant.key)
		if err != nil {
			return nil, err
		}
		parts = append(parts, "tenant", memo.panel.tenancy.model.PkgPath(), memo.panel.tenancy.model.Name(), id)
	}

	return parts, nil
}

// AllowsParticipant rechecks panel access, email verification and tenant membership
// for a possible participant rather than the user making the request.
func (c *Context) AllowsParticipant[U auth.Authenticatable](participant *U) (bool, error) {
	memo := memoOf(c)
	if memo == nil || memo.panel == nil || participant == nil {
		return false, nil
	}
	login, ok := memo.panel.auth.(*PanelLogin[U])
	if !ok || !login.allows(participant) {
		return false, nil
	}
	if login.verification {
		verified, supported := emailVerified(participant)
		if !supported || (!verified && login.verificationRequired(participant)) {
			return false, nil
		}
	}
	if memo.panel.HasTenancy() {
		tenant, ok := c.Value(tenantKey{}).(*identifiedTenant)
		if !ok || tenant.panel != memo.panel {
			return false, nil
		}

		return tenant.allows(c, participant)
	}

	return true, nil
}

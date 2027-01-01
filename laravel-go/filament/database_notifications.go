package filament

import (
	"cmp"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"reflect"
	"slices"
	"strings"
	"time"
	"uuid"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/schema"
	"go.laravel.com/web"
)

const notificationsTable = "filament_notifications"

// CreateNotificationsTable is the migration for panel notifications.
func CreateNotificationsTable(ctx context.Context) error {
	return schema.Create(ctx, notificationsTable, func(table *schema.Blueprint) {
		table.String("id").Length(36).Primary()
		table.String("scope").Length(64)
		table.String("kind").Length(16)
		table.LongText("data")
		table.Boolean("is_read").Default(false)
		table.BigInteger("created_at")
		table.Index("scope", "kind", "is_read")
		table.Index("scope", "created_at", "id")
	})
}

// DatabaseNotifications enables stored notifications for authenticated panel pages.
func (p *Panel) DatabaseNotifications[V bool | func(*Context) (bool, error)](condition V) *Panel {
	p.databaseNotifications = NewProp[bool](condition)

	return p
}

// Panel selects the destination instead of the current panel.
func (n *Notification) Panel(panel *Panel) *Notification {
	n.panel = panel

	return n
}

// Tenant selects the destination tenant instead of the panel's current tenant.
func (n *Notification) Tenant[T any](tenant *T) *Notification {
	n.tenant = tenant

	return n
}

// SendToDatabase stores the content as a new unread notification for each recipient.
func (n *Notification) SendToDatabase[U auth.Authenticatable](ctx context.Context, users ...U) error {
	message, err := n.resolve(ctx)
	if err != nil {
		return err
	}

	return storeNotifications(ctx, n, users, "notification", message.notificationContent, false)
}

// SendToDatabaseAndDispatch stores the notification and signals open pages after commit.
func (n *Notification) SendToDatabaseAndDispatch[U auth.Authenticatable](ctx context.Context, users ...U) error {
	message, err := n.resolve(ctx)
	if err != nil {
		return err
	}

	return storeNotifications(ctx, n, users, "notification", message.notificationContent, true)
}

// SendOnNextVisit delivers a popup once, without adding it to the stored list.
func (n *Notification) SendOnNextVisit(ctx context.Context, user auth.Authenticatable) error {
	message, err := n.resolve(ctx)
	if err != nil {
		return err
	}

	return storeNotifications(ctx, n, []auth.Authenticatable{user}, "popup", message, false)
}

func (n *Notification) scope(ctx context.Context, user auth.Authenticatable) (string, error) {
	panel := n.panel
	if current := memoOf(ctx); current != nil && panel == nil {
		panel = current.panel
	}
	if panel == nil {
		return "", errors.New("filament: specify the notification panel outside a panel request")
	}

	tenant := n.tenant
	if current, ok := ctx.Value(tenantKey{}).(*identifiedTenant); ok && current.panel == panel && tenant == nil {
		tenant = current.record
	}
	var owner string
	if panel.HasTenancy() || tenant != nil {
		value := reflect.Indirect(reflect.ValueOf(tenant))
		if !value.IsValid() || value.Type() != panel.tenancy.model {
			return "", errors.New("filament: the notification tenant must match the panel")
		}
		field, err := model.KeyField(value.Type())
		if err != nil {
			return "", err
		}
		id := value.FieldByIndex(field.Index)
		if id.IsZero() {
			return "", errors.New("filament: a notification tenant needs a non-zero key")
		}
		owner = fmt.Sprintf("%q:%s:%v", value.Type().PkgPath(), value.Type(), id.Interface())
	}

	value := reflect.Indirect(reflect.ValueOf(user))
	if !value.IsValid() || user.AuthIdentifier() == "" {
		return "", errors.New("filament: a notification recipient needs an authentication identifier")
	}
	recipient := value.Type().String() + ":" + user.AuthIdentifier()
	key := sha256.Sum256(fmt.Appendf(nil, "%q:%q:%q:%q", panel.id, owner, value.Type().PkgPath(), recipient))

	return hex.EncodeToString(key[:]), nil
}

func (n *Notification) scopes[U auth.Authenticatable](ctx context.Context, users []U) ([]string, error) {
	scopes := make([]string, 0, len(users))
	for _, user := range users {
		scope, err := n.scope(ctx, user)
		if err != nil {
			return nil, err
		}
		scopes = append(scopes, scope)
	}

	return scopes, nil
}

func storeNotifications[U auth.Authenticatable](ctx context.Context, notification *Notification, users []U, kind string, data any, dispatch bool) error {
	encoded, err := json.Marshal(data)
	if err != nil || len(users) == 0 {
		return err
	}
	scopes, err := notification.scopes(ctx, users)
	if err != nil {
		return err
	}
	rows := make([]db.Values, 0, len(scopes))
	for _, scope := range scopes {
		rows = append(rows, db.Values{
			"scope": scope, "id": uuid.NewV7().String(), "kind": kind, "data": string(encoded), "created_at": time.Now().UnixMicro(),
		})
	}

	// tenantquery:allow db.Table: Each row carries the destination panel, tenant and recipient scope.
	if err := db.Table(notificationsTable).Insert(ctx, rows...); err != nil || !dispatch {
		return err
	}

	return signalNotifications(ctx, scopes, nil)
}

type databaseNotifications struct {
	scope string
	token string
	panel *Panel
}

type databaseNotificationProps struct {
	Scope       string `json:"scope"`
	UnreadCount int    `json:"unreadCount"`
}

func (p *Panel) notificationsFor(ctx context.Context, condition Prop[bool]) (*databaseNotifications, error) {
	if p.auth == nil || auth.ID(ctx) == "" || !slices.Contains(p.pages, memoOf(ctx).page) {
		return nil, nil
	}
	if enabled, err := condition.Resolve(newContext(ctx, nil)); !enabled || err != nil {
		return nil, err
	}
	user := p.auth.currentUser(ctx).(auth.Authenticatable)
	scope, err := NewNotification().scope(ctx, user)
	if err != nil {
		return nil, err
	}
	token, err := notificationToken(ctx, scope)
	if err != nil {
		return nil, err
	}

	return &databaseNotifications{scope: scope, token: token, panel: p}, nil
}

func notificationToken(ctx context.Context, scope string) (string, error) {
	encrypter, err := crypt.From(ctx)
	if err != nil {
		return "", err
	}
	mac := hmac.New(sha256.New, encrypter.Keys()[0])
	mac.Write([]byte(scope))

	return hex.EncodeToString(mac.Sum(nil)), nil
}

func (d *databaseNotifications) query() *db.Query {
	// tenantquery:allow db.Table: The scope includes the panel, tenant and authenticated recipient's type and identifier.
	return db.Table(notificationsTable).WhereEq("scope", d.scope)
}

func (d *databaseNotifications) unreadCount(ctx context.Context) (int, error) {
	unread := d.query().WhereEq("is_read", false)
	count, err := unread.WhereEq("kind", "notification").Count(ctx)
	if err != nil {
		return 0, err
	}
	references, err := d.references(ctx, unread)

	return count + len(references), err
}

func (p *Panel) notificationProps(ctx context.Context, request *web.Request) (*databaseNotificationProps, []popup, error) {
	center, err := p.notificationsFor(ctx, p.databaseNotifications)
	if err != nil || center == nil {
		return nil, nil, err
	}
	ctx = db.Writer(ctx)
	count, err := center.unreadCount(ctx)
	if err != nil {
		return nil, nil, err
	}
	props := &databaseNotificationProps{Scope: center.token, UnreadCount: count}
	if request.Method != http.MethodGet || request.Header.Get("X-Inertia-Partial-Component") != "" || strings.EqualFold(request.Header.Get("Purpose"), "prefetch") || strings.Contains(request.Header.Get("Sec-Purpose"), "prefetch") {
		return props, nil, nil
	}

	popups, err := center.pullPopups(ctx)

	return props, popups, err
}

type notificationRow struct {
	ID, Data  string
	IsRead    bool
	CreatedAt int64
}

func (d *databaseNotifications) pullPopups(ctx context.Context) ([]popup, error) {
	query := d.query().WhereEq("kind", "popup")
	rows, err := query.Select("id", "data").OrderBy("created_at").OrderBy("id").Get[notificationRow](ctx)
	if err != nil {
		return nil, err
	}
	var messages []popup
	for _, row := range rows {
		var message popup
		if err := json.Unmarshal([]byte(row.Data), &message); err != nil {
			return nil, err
		}
		// Only the first of two concurrent visits should flash the popup.
		deleted, err := query.WhereEq("id", row.ID).Delete(ctx)
		if err != nil {
			return nil, err
		}
		if deleted > 0 {
			message.ID = cmp.Or(message.ID, row.ID)
			messages = append(messages, message)
		}
	}

	return messages, nil
}

func (p *Panel) callDatabaseNotifications(ctx context.Context, request *methodRequest) *web.Response {
	center, err := p.notificationsFor(ctx, p.databaseNotifications)
	if err != nil {
		return web.Fail(err)
	}
	scope, _ := request.Arguments["scope"].(string)
	if center == nil || !hmac.Equal([]byte(center.token), []byte(scope)) {
		return localization.Abort(ctx, http.StatusNotFound)
	}
	// The signal can reach a different request before a replica sees the write.
	ctx = db.Writer(ctx)
	if request.Method == "getUnreadCount" {
		count, err := center.unreadCount(ctx)
		if err != nil {
			return web.Fail(err)
		}

		return web.JSON(map[string]any{"result": map[string]int{"unreadCount": count}})
	}
	page := 1
	if value := request.Arguments["page"]; value != nil {
		number, ok := value.(float64)
		if !ok || number < 1 || number > 1_000_000 || float64(int(number)) != number {
			return localization.Abort(ctx, http.StatusUnprocessableEntity)
		}
		page = int(number)
	}
	var id string
	switch request.Method {
	case "removeNotification", "markNotificationAsRead", "markNotificationAsUnread":
		id, _ = request.Arguments["id"].(string)
		if _, err := uuid.Parse(id); err != nil {
			return localization.Abort(ctx, http.StatusUnprocessableEntity)
		}
	case "getNotifications", "markAllNotificationsAsRead", "clearNotifications":
	default:
		return localization.Abort(ctx, http.StatusNotFound)
	}

	references, err := center.references(ctx, center.query())
	if err != nil {
		return web.Fail(err)
	}
	visible := center.query().WhereGroup(func(query *db.Query) *db.Query {
		return query.WhereIn("id", slices.Collect(maps.Keys(references))).OrWhereEq("kind", "notification")
	})
	target := visible
	if id != "" {
		target = target.WhereEq("id", id)
	}
	switch request.Method {
	case "removeNotification", "clearNotifications":
		_, err = target.Delete(ctx)
	case "markNotificationAsRead", "markAllNotificationsAsRead":
		_, err = target.WhereEq("is_read", false).Update(ctx, db.Values{"is_read": true})
	case "markNotificationAsUnread":
		_, err = target.Update(ctx, db.Values{"is_read": false})
	}
	if err != nil {
		return web.Fail(err)
	}

	const size = 50
	rows, err := visible.Select("id", "data", "is_read", "created_at").OrderByDesc("created_at").OrderByDesc("id").Offset((page - 1) * size).Limit(size + 1).Get[notificationRow](ctx)
	if err != nil {
		return web.Fail(err)
	}
	items := make([]map[string]any, 0, len(rows))
	for _, row := range rows[:min(len(rows), size)] {
		var content any = json.RawMessage(row.Data)
		if reference := references[row.ID]; reference != nil {
			message, err := reference.resolve(ctx)
			if err != nil {
				return web.Fail(err)
			}
			content = message.notificationContent
		}
		items = append(items, map[string]any{"id": row.ID, "read": row.IsRead, "createdAt": time.UnixMicro(row.CreatedAt).UTC(), "content": content})
	}
	count, err := visible.WhereEq("is_read", false).Count(ctx)
	if err != nil {
		return web.Fail(err)
	}

	return web.JSON(map[string]any{"result": map[string]any{"items": items, "hasMore": len(rows) > size, "unreadCount": count}})
}

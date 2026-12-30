package filament

import (
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"html"
	"net/http"
	"net/url"
	"os"
	"path"
	"reflect"
	"strings"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/subjects"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/queue"
	"go.laravel.com/storage"
	"go.laravel.com/web"
)

type processFile struct {
	ReceiptID, Payload string
}

type fileRows struct {
	chunk     Prop[int]
	maximum   *Prop[int]
	delimiter *Prop[string]
	options   Prop[map[string]any]
}

type fileLimits struct{ ChunkSize, Maximum int }

func (r fileRows) resolve(ctx *Context) (fileLimits, error) {
	var limits fileLimits
	var err error
	limits.ChunkSize, err = r.chunk.Resolve(ctx)
	if err != nil {
		return limits, err
	}
	if r.maximum != nil {
		limits.Maximum, err = r.maximum.Resolve(ctx)
		if err != nil {
			return limits, err
		}
	}
	if limits.ChunkSize < 1 || r.maximum != nil && limits.Maximum < 1 {
		return limits, errors.New("filament: chunk size and maximum rows must be positive")
	}

	return limits, nil
}

func (l fileLimits) check(ctx context.Context, count int, field string) error {
	if l.Maximum > 0 && count > l.Maximum {
		return wire.InvalidArguments(field, localization.Get(ctx, "filament-actions::files.validation.max_rows", "count", l.Maximum))
	}

	return nil
}

type fileOrigin struct {
	ComponentOrigin
	Host, RawQuery string
}

type fileRequest struct {
	ReceiptID, Tenant string
	Origin            fileOrigin
	Input             json.RawMessage
	Import            bool
	Locale            string
}

type fileResult struct {
	file                    *os.File
	disk, name, title, body string
	rows                    int
	failed, skipped         int
	modifier                importNotificationModifier
}

type fileDownload struct {
	Identity   ActionReceiptIdentity
	Origin     fileOrigin
	Disk, Path string
	Import     bool
}

type fileBinding struct {
	registeredAction
	model, definition reflect.Type
}

func (r *modelRecords[T]) bindFile[Input importInput | exportInput](template *Action, definition any, prepare func(*Context, map[string]any) (Input, error), process func(*Context, []byte) (*fileResult, error)) registeredAction {
	binding := receiptBinding[map[string]any, ActionReceipt]{template: template, guard: func(ctx context.Context, _ ActionRequest[map[string]any]) (bool, error) {
		return false, r.authorizeViewAny(ctx)
	}}
	if r.host != nil {
		binding.resource = r.host
	}
	method := Method{writes: true, call: func(ctx *Context, data map[string]any) (any, error) {
		input, err := prepare(ctx, data)
		if err != nil {
			return nil, err
		}
		mounted := binding
		mounted.mounted = ctx
		result, err := mounted.invoke(ctx.Context, nil, "", func(accepted context.Context) (ActionReceipt, error) {
			here := *ctx
			here.Context = accepted

			return startFile(&here, input)
		})
		if upload, ok := any(input).(importInput); ok && err != nil {
			upload.delete(ctx)
		}

		return pageHandlerResult(result, err)
	}}
	registered := r.bindResourceAction(template, func(ctx context.Context, _ *T) error {
		memo := memoOf(ctx)

		return auth.Allow(memo != nil && memo.panel != nil && memo.panel.auth != nil && (r.host == nil || memo.panel.resources[r.host.slug] == r.host))
	}, method)
	registered.receipts = binding.methods(nil)
	registered.processFile = process
	template.resourceAction.file = &fileBinding{registered, r.resourceModel(), reflect.TypeOf(definition)}

	return registered
}

func (f *fileBinding) identity(ctx *Context) (receiptIdentity, error) {
	origin := CaptureComponentOrigin(ctx)
	if origin == nil || !f.isRegistered(ctx) || ctx.recordAction != nil {
		return receiptIdentity{}, auth.DenyAsNotFound()
	}
	resource, _ := f.owner.(ResourceReader)
	identity, err := actionReceiptIdentity(ctx, resource, f.template)
	if err != nil {
		return receiptIdentity{}, err
	}
	model, err := subjects.ModelDigest(ctx, f.model, identity.Resource)
	if err != nil {
		return receiptIdentity{}, err
	}
	if !f.template.registered {
		identity.Resource = ""
	}
	definition := f.definition
	if definition.Kind() == reflect.Pointer {
		definition = definition.Elem()
	}
	var operation any = "import"
	if f.template.export != nil {
		operation = f.template.export.bulk
	}
	identity.Mount, err = receiptHash(origin, []any{identity.Scope, ctx.Request().Host, ctx.Request().URL.RawQuery, model, definition.PkgPath(), definition.String(), operation})

	return identity, err
}

func startFile(ctx *Context, input any) (ActionReceipt, error) {
	origin := CaptureComponentOrigin(ctx)
	if origin == nil || memoOf(ctx).panel.auth == nil {
		return ActionReceipt{}, errors.New("filament: file actions require a registered page and panel authentication")
	}
	data, err := json.Marshal(input)
	if err != nil {
		return ActionReceipt{}, err
	}
	receipt, err := AcceptAction(ctx)
	if err != nil {
		return receipt, err
	}
	// Tenant middleware has removed the methods signature from RawQuery, not RequestURI.
	request := ctx.Request()
	_, importing := input.(importInput)
	payload, err := crypt.Encrypt(ctx, fileRequest{
		ReceiptID: receipt.ID, Tenant: request.PathValue("tenant"), Input: data,
		Import: importing, Locale: lang.Locale(ctx),
		Origin: fileOrigin{ComponentOrigin: *origin, Host: request.Host, RawQuery: request.URL.RawQuery},
	})
	if err != nil {
		return receipt, err
	}
	_, err = queue.Dispatch(ctx, processFile{ReceiptID: receipt.ID, Payload: payload})

	return receipt, err
}

func (j processFile) Handle(ctx context.Context) error {
	input, err := crypt.Decrypt[fileRequest](ctx, j.Payload)
	if err != nil || input.ReceiptID != j.ReceiptID {
		_, err = FailActionReceipt(ctx, j.ReceiptID, nil)
		return err
	}
	if input.Import {
		return j.importFile(lang.WithLocale(db.Writer(ctx), input.Locale), input)
	}
	identity, err := AcceptedActionIdentity(ctx, j.ReceiptID)
	if err != nil || identity == nil {
		return err
	}
	if err := j.process(db.Writer(ctx), *identity, input, &fileDownload{}); err != nil {
		laravel.Report(ctx, err)
		_, err = FailActionReceipt(ctx, j.ReceiptID, nil)

		return err
	}

	return nil
}

func (j processFile) Failed(ctx context.Context, _ error) error {
	_, err := MarkActionReceiptUnknown(ctx, j.ReceiptID)
	if input, failure := crypt.Decrypt[fileRequest](ctx, j.Payload); err == nil && failure == nil && input.Import && input.ReceiptID == j.ReceiptID {
		input.deleteImport(ctx)
	}

	return err
}

func (j processFile) importFile(ctx context.Context, input fileRequest) error {
	var download fileDownload
	_, err := runActionTransaction(ctx, func(ctx context.Context) (struct{}, error) {
		// Serialize deliveries before the first write, including on SQLite where SELECT FOR UPDATE is a no-op.
		// tenantquery:allow db.Table: Only the encrypted job can supply this server-issued receipt ID.
		claimed, err := db.Table(receiptsTable).WhereEq("id", j.ReceiptID).WhereEq("outcome", "accepted").Update(ctx, db.Values{"evidence": "importing"})
		if err != nil || claimed != 1 {
			return struct{}{}, err
		}
		identity, err := AcceptedActionIdentity(ctx, j.ReceiptID)
		if err != nil || identity == nil {
			return struct{}{}, err
		}

		return struct{}{}, j.process(ctx, *identity, input, &download)
	})
	if _, committed := errors.AsType[*db.AfterCommitError](err); err != nil && !committed {
		// SQL errors and hook errors can contain sensitive values. Only report the type.
		if _, denied := errors.AsType[*auth.Denial](err); !denied {
			laravel.Report(ctx, fmt.Errorf("filament: import job failed: %T", err))
		}
		rolledBack, err := FailActionReceipt(ctx, j.ReceiptID, nil)
		if err != nil {
			return err
		}
		// A lost commit acknowledgement must not break an already published failure link.
		if rolledBack && download.Path != "" {
			_ = storage.Use(download.Disk).Delete(context.WithoutCancel(ctx), download.Path)
		}
	}
	input.deleteImport(ctx)

	return nil
}

func (j processFile) process(ctx context.Context, identity ActionReceiptIdentity, input fileRequest, download *fileDownload) error {
	if identity.Target != "" {
		return auth.DenyAsNotFound()
	}
	panel, current, user, err := queuedPage(ctx, identity, input.Tenant, input.Origin.Host, input.Origin.RawQuery)
	if err != nil {
		return err
	}
	*download = fileDownload{Identity: identity, Origin: input.Origin, Import: input.Import}
	here, registered, err := panel.fileAction(current, *download)
	if err != nil {
		return err
	}
	result, err := registered.processFile(here, input.Input)
	if err != nil {
		return err
	}
	if result.file != nil {
		defer removeTemporaryFile(result.file)
	}
	download.Disk = result.disk

	return result.publish(here, j.ReceiptID, user, download)
}

// A synchronous queue may still carry the respondent's panel, user and tenant.
func queuedPage(ctx context.Context, identity ActionReceiptIdentity, tenantKeyValue, host, query string) (*Panel, *web.Request, auth.Authenticatable, error) {
	registry, ok := optionalServices[*inspectedPanels](ctx)
	if !ok || registry.panels[identity.Panel] == nil {
		return nil, nil, nil, auth.DenyAsNotFound()
	}
	panel := registry.panels[identity.Panel]
	if panel.auth == nil || panel.HasTenancy() != (tenantKeyValue != "") {
		return nil, nil, nil, auth.DenyAsNotFound()
	}
	ctx = context.WithValue(ctx, memoKey{}, nil)
	ctx = context.WithValue(ctx, tenantKey{}, nil)
	ctx = context.WithValue(ctx, panelKey{}, panel)
	ctx, user, err := panel.auth.queuedRequester(ctx, identity)
	if err != nil {
		return nil, nil, nil, err
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, panel.path, nil)
	if err != nil {
		return nil, nil, nil, err
	}
	request.Host = host
	request.URL.RawQuery = query
	request.SetPathValue("tenant", tenantKeyValue)
	current := web.NewRequest(request).WithContext(ctx)
	if panel.HasTenancy() {
		tenant, err := panel.tenancy.identify(current, panel, user, tenantKeyValue)
		if err != nil || tenant == nil {
			return nil, nil, nil, cmpError(err, auth.DenyAsNotFound())
		}
		current = current.WithContext(context.WithValue(ctx, tenantKey{}, tenant))
	}

	return panel, current, user, nil
}

func (a *PanelLogin[U]) queuedRequester(ctx context.Context, identity ActionReceiptIdentity) (context.Context, auth.Authenticatable, error) {
	if identity.RequesterType != receiptModelTable(new(U)) {
		return nil, nil, auth.DenyAsNotFound()
	}
	user, err := auth.ModelUsers[U]{}.Find(ctx, identity.RequesterID)
	if err != nil {
		return nil, nil, err
	}
	if user == nil || (*user).AuthIdentifier() != identity.RequesterID || !a.allows(user) {
		return nil, nil, auth.DenyAsNotFound()
	}
	if verified, _ := emailVerified(user); a.verification && !verified && a.verificationRequired(user) {
		return nil, nil, auth.DenyAsNotFound()
	}

	return auth.WithUser(ctx, user), any(user).(auth.Authenticatable), nil
}

func (p *Panel) fileAction(request *web.Request, download fileDownload) (*Context, registeredAction, error) {
	identity, origin := download.Identity, download.Origin
	if origin.Host != request.Host || identity.Mount == "" || p.auth == nil || p.id != identity.Panel || auth.ID(request) != identity.RequesterID || receiptModelTable(p.auth.currentUser(request)) != identity.RequesterType {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	tenant, _ := request.Value(tenantKey{}).(*identifiedTenant)
	if (tenant != nil) != (identity.TenantID != "") {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	if tenant != nil {
		key, err := keys.Model(tenant.key)
		if err != nil || tenant.panel != p || receiptModelTable(tenant.record) != identity.TenantType || identity.TenantID != key {
			return nil, registeredAction{}, auth.DenyAsNotFound()
		}
	}
	bound, err := origin.bindWithQuery(p.withMemo(request, nil), p, origin.RawQuery)
	if err != nil {
		return nil, registeredAction{}, err
	}
	if bound == nil || bound.disabled {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	action, ok := bound.component.(*Action)
	if !ok || (action.imports != nil) != download.Import || action.resourceAction == nil || action.resourceAction.file == nil || action.receipts == nil || action.isRegistered == nil || !action.isRegistered(bound.ctx) {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	file := action.resourceAction.file
	if identity.Resource != "" {
		resource := p.resources[identity.Resource]
		if resource == nil || action.lookup == nil || action.lookup.template != resource.action(identity.Action).template {
			return nil, registeredAction{}, auth.DenyAsNotFound()
		}
		// A placement can replace the action's settings, but cannot relax the registration's access rules.
		if download.Import {
			if err := file.template.authorizer()(bound.ctx); err != nil {
				return nil, registeredAction{}, err
			}
			for _, restriction := range []Prop[bool]{file.template.hidden, file.template.disabled} {
				if restricted, err := restriction.Resolve(bound.ctx); err != nil || restricted {
					return nil, registeredAction{}, auth.DenyAsNotFound()
				}
			}
		}
	} else if action.lookup != nil {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	current, err := file.identity(bound.ctx)
	if err != nil || current.Mount != identity.Mount || current.Resource != identity.Resource || current.Action != identity.Action {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	tree := bound.ctx.where.tree
	index := tree.indexOf(origin.Component)
	if usable, _, err := tree.usable(bound.ctx, index, bound.ctx.State, true); err != nil || !usable {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}

	return bound.ctx, file.registeredAction, nil
}

func (f *fileResult) publish(ctx *Context, receiptID string, user auth.Authenticatable, download *fileDownload) error {
	panel := memoOf(ctx).panel
	notification := NewNotification().Panel(panel).Title(f.title).Body(f.body)
	if download.Import && f.failed == 0 {
		_, err := f.notify(ctx, receiptID, user, notification, true)
		return err
	}
	if !privateFileDisk(config.From(ctx).Filesystems, f.disk, 0) || !safeFileName(f.name) {
		return errors.New("filament: a file requires a private disk and a safe relative path")
	}
	// A losing concurrent delivery must not replace or delete the winner's file.
	download.Path = "filament-files/" + rand.Text() + "/" + f.name
	disk := storage.Use(f.disk)
	published := false
	defer func() {
		if !published && !download.Import {
			if err := disk.Delete(context.WithoutCancel(ctx), download.Path); err != nil {
				laravel.Report(ctx, err)
			}
		}
	}()
	if _, err := f.file.Seek(0, 0); err != nil {
		return err
	}
	if err := disk.WriteStream(ctx, download.Path, f.file); err != nil {
		return err
	}
	token, err := crypt.Encrypt(ctx, *download)
	if err != nil {
		return err
	}
	link := strings.TrimSuffix(panel.requestPath(ctx), "/") + "/filament-files/download?file=" + url.QueryEscape(token)
	label := "filament-actions::files.download.label"
	if download.Import {
		label = "filament-actions::import.notifications.completed.actions.download_failed_rows_csv.label"
	}
	label = localization.Get(ctx, label)
	body := HTMLString(html.EscapeString(f.body) + ` <a href="` + html.EscapeString(link) + `">` + html.EscapeString(label) + `</a>`)
	published, err = f.notify(ctx, receiptID, user, notification.Body(body), download.Import)

	return err
}

func (f *fileResult) notify(ctx context.Context, receiptID string, user auth.Authenticatable, notification *Notification, importing bool) (bool, error) {
	data := map[string]any{"rows": f.rows}
	settle := CompleteActionReceipt
	notification.Success()
	if importing {
		data["failed"], data["skipped"] = f.failed, f.skipped
		if f.failed > 0 && f.rows == 0 {
			settle = FailActionReceipt
			notification.Danger()
		} else if f.failed > 0 {
			settle = PartialSuccessActionReceipt
			notification.Warning()
		}
		if f.modifier != nil {
			f.modifier.ModifyCompletedNotification(notification, f.rows, f.failed, f.skipped)
		}
	}
	var won bool
	err := db.Transaction(ctx, func(ctx context.Context) error {
		var err error
		won, err = settle(ctx, receiptID, data)
		if importing && err == nil && !won {
			return errors.New("filament: could not settle the import receipt")
		}
		if err != nil || !won {
			return err
		}

		return notification.SendToDatabase(ctx, user)
	})

	return err == nil && won, err
}

func (p *Panel) downloadFile(request *web.Request) *web.Response {
	download, err := crypt.Decrypt[fileDownload](request, request.URL.Query().Get("file"))
	if err != nil || !strings.HasPrefix(download.Path, "filament-files/") || !safeFileName(download.Path) || !privateFileDisk(config.From(request).Filesystems, download.Disk, 0) {
		return localization.Abort(request, http.StatusNotFound)
	}
	if _, _, err := p.fileAction(request, download); err != nil {
		return localization.Abort(request, http.StatusNotFound)
	}

	return web.DiskDownload(storage.Use(download.Disk), download.Path, path.Base(download.Path)).WithHeader("Cache-Control", "private, no-store")
}

func privateFileDisk(filesystems config.Filesystems, name string, depth int) bool {
	if name == "" || name == "public" || depth >= len(filesystems.Disks) {
		return false
	}
	switch disk := filesystems.Disks[name].(type) {
	case config.LocalDisk:
		return !disk.Public
	case config.S3Disk:
		return strings.TrimSpace(disk.Bucket) != "" && disk.URL == ""
	case config.ReadThroughDisk:
		return disk.Promotion == config.PromoteNever && privateFileDisk(filesystems, disk.Primary, depth+1) && privateFileDisk(filesystems, disk.Fallback, depth+1)
	default:
		return false
	}
}

func safeFileName(name string) bool {
	if strings.ContainsAny(name, `\:`) || strings.ContainsFunc(name, func(char rune) bool { return unicode.Is(unicode.C, char) }) {
		return false
	}
	for part := range strings.SplitSeq(name, "/") {
		if part == "" || strings.Trim(part, " .") != part {
			return false
		}
	}

	return true
}

func removeTemporaryFile(file *os.File) {
	_ = file.Close()
	_ = os.Remove(file.Name())
}

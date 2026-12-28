package filament

import (
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"html"
	"net/http"
	"net/url"
	"os"
	"path"
	"strings"
	"unicode"

	"github.com/filamentphp/filament-laravel-go/internal/keys"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
	"github.com/filamentphp/filament-laravel-go/internal/wire"
	laravel "go.laravel.com"
	"go.laravel.com/auth"
	"go.laravel.com/config"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/queue"
	"go.laravel.com/storage"
	"go.laravel.com/web"
)

type processFile struct {
	ReceiptID, Payload string
}

type fileRows struct {
	chunk   Prop[int]
	maximum *Prop[int]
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
	RawQuery string
}

type fileRequest struct {
	ReceiptID, Tenant string
	Origin            fileOrigin
	Input             json.RawMessage
}

type fileResult struct {
	file                    *os.File
	disk, name, title, body string
	rows                    int
}

type fileDownload struct {
	Identity   ActionReceiptIdentity
	Origin     fileOrigin
	Disk, Path string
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
	payload, err := crypt.Encrypt(ctx, fileRequest{
		ReceiptID: receipt.ID, Tenant: request.PathValue("tenant"), Input: data,
		Origin: fileOrigin{ComponentOrigin: *origin, RawQuery: request.URL.RawQuery},
	})
	if err != nil {
		return receipt, err
	}
	_, err = queue.Dispatch(ctx, processFile{ReceiptID: receipt.ID, Payload: payload})

	return receipt, err
}

func (j processFile) Handle(ctx context.Context) error {
	identity, err := AcceptedActionIdentity(ctx, j.ReceiptID)
	if err != nil || identity == nil {
		return err
	}
	if err := j.process(db.Writer(ctx), *identity); err != nil {
		laravel.Report(ctx, err)
		_, err = FailActionReceipt(ctx, j.ReceiptID, nil)

		return err
	}

	return nil
}

func (j processFile) Failed(ctx context.Context, _ error) error {
	_, err := MarkActionReceiptUnknown(ctx, j.ReceiptID)

	return err
}

func (j processFile) process(ctx context.Context, identity ActionReceiptIdentity) error {
	input, err := crypt.Decrypt[fileRequest](ctx, j.Payload)
	if err != nil || input.ReceiptID != j.ReceiptID || identity.Target != "" {
		return auth.DenyAsNotFound()
	}
	registry, ok := optionalServices[*inspectedPanels](ctx)
	if !ok || registry.panels[identity.Panel] == nil {
		return auth.DenyAsNotFound()
	}
	panel := registry.panels[identity.Panel]
	if panel.auth == nil || panel.HasTenancy() != (input.Tenant != "") {
		return auth.DenyAsNotFound()
	}
	ctx, user, err := panel.auth.fileRequester(ctx, identity)
	if err != nil {
		return err
	}
	ctx = context.WithValue(ctx, panelKey{}, panel)
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, panel.path, nil)
	if err != nil {
		return err
	}
	request.URL.RawQuery = input.Origin.RawQuery
	request.SetPathValue("tenant", input.Tenant)
	current := web.NewRequest(request).WithContext(ctx)
	if panel.HasTenancy() {
		tenant, err := panel.tenancy.identify(current, panel, user, input.Tenant)
		if err != nil {
			return err
		}
		if tenant == nil {
			return auth.DenyAsNotFound()
		}
		current = current.WithContext(context.WithValue(ctx, tenantKey{}, tenant))
	}
	here, registered, err := panel.fileAction(current, identity, input.Origin)
	if err != nil {
		return err
	}
	result, err := registered.processFile(here, input.Input)
	if err != nil {
		return err
	}
	defer removeTemporaryFile(result.file)

	return result.publish(here, j.ReceiptID, user, fileDownload{Identity: identity, Origin: input.Origin, Disk: result.disk})
}

func (a *PanelLogin[U]) fileRequester(ctx context.Context, identity ActionReceiptIdentity) (context.Context, auth.Authenticatable, error) {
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

func (p *Panel) hasFileActions() bool {
	for _, resource := range p.resources {
		for _, registered := range resource.registeredActions() {
			if registered.processFile != nil {
				return true
			}
		}
	}

	return false
}

func (p *Panel) fileAction(request *web.Request, identity ActionReceiptIdentity, origin fileOrigin) (*Context, registeredAction, error) {
	resource := p.resources[identity.Resource]
	if resource == nil || p.auth == nil || p.id != identity.Panel || auth.ID(request) != identity.RequesterID || receiptModelTable(p.auth.currentUser(request)) != identity.RequesterType {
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
	registered := resource.action(identity.Action)
	if registered.processFile == nil {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	bound, err := origin.bindWithQuery(p.withMemo(request, nil), p, origin.RawQuery)
	if err != nil {
		return nil, registeredAction{}, err
	}
	if bound == nil {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	action, ok := bound.component.(*Action)
	if !ok || action.lookup == nil || action.lookup.template != registered.template || action.isRegistered == nil || !action.isRegistered(bound.ctx) {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}
	tree := bound.ctx.where.tree
	index := tree.indexOf(origin.Component)
	if usable, _, err := tree.usable(bound.ctx, index, bound.ctx.State, true); err != nil || !usable {
		return nil, registeredAction{}, auth.DenyAsNotFound()
	}

	return bound.ctx, registered, nil
}

func (f *fileResult) publish(ctx *Context, receiptID string, user auth.Authenticatable, download fileDownload) error {
	if !privateFileDisk(config.From(ctx).Filesystems, f.disk, 0) || !safeFileName(f.name) {
		return errors.New("filament: a file requires a private disk and a safe relative path")
	}
	// A losing concurrent delivery must not replace or delete the winner's file.
	download.Path = "filament-files/" + rand.Text() + "/" + f.name
	disk := storage.Use(f.disk)
	published := false
	defer func() {
		if !published {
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
	token, err := crypt.Encrypt(ctx, download)
	if err != nil {
		return err
	}
	panel := memoOf(ctx).panel
	link := strings.TrimSuffix(panel.requestPath(ctx), "/") + "/filament-files/download?file=" + url.QueryEscape(token)
	label := localization.Get(ctx, "filament-actions::files.download.label")
	body := HTMLString(html.EscapeString(f.body) + ` <a href="` + html.EscapeString(link) + `">` + html.EscapeString(label) + `</a>`)
	var won bool
	err = db.Transaction(ctx, func(ctx context.Context) error {
		var err error
		won, err = CompleteActionReceipt(ctx, receiptID, map[string]any{"rows": f.rows})
		if err != nil || !won {
			return err
		}

		return NewNotification().Panel(panel).Success().Title(f.title).Body(body).SendToDatabase(ctx, user)
	})
	published = err == nil && won

	return err
}

func (p *Panel) downloadFile(request *web.Request) *web.Response {
	download, err := crypt.Decrypt[fileDownload](request, request.URL.Query().Get("file"))
	if err != nil || !strings.HasPrefix(download.Path, "filament-files/") || !safeFileName(download.Path) || !privateFileDisk(config.From(request).Filesystems, download.Disk, 0) {
		return localization.Abort(request, http.StatusNotFound)
	}
	if _, _, err := p.fileAction(request, download.Identity, download.Origin); err != nil {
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

package filament

import (
	"cmp"
	"strings"

	"go.laravel.com/config"
)

type brandingSettings struct {
	name, logo, darkModeLogo, favicon Prop[string]
}

// BrandName sets the name shown at the top of the panel, instead of the app's
// name from config.App.Name. A blank name uses the app's name.
func (p *Panel) BrandName[V string | func(*Context) (string, error)](name V) *Panel {
	p.branding.name = NewProp[string](name)

	return p
}

// BrandLogo shows the image at this URL instead of the brand name. It's also
// used in dark mode unless DarkModeBrandLogo sets another.
func (p *Panel) BrandLogo[V string | func(*Context) (string, error)](logo V) *Panel {
	p.branding.logo = NewProp[string](logo)

	return p
}

// DarkModeBrandLogo shows the image at this URL instead of the brand name in
// dark mode.
func (p *Panel) DarkModeBrandLogo[V string | func(*Context) (string, error)](logo V) *Panel {
	p.branding.darkModeLogo = NewProp[string](logo)

	return p
}

// Favicon replaces the app's favicon on the panel's pages with the image at
// this URL.
func (p *Panel) Favicon[V string | func(*Context) (string, error)](url V) *Panel {
	p.branding.favicon = NewProp[string](url)

	return p
}

// resolveBranding adds the brand name, logos and favicon for this request to
// the panel's props, leaving out blank ones and falling back to the app's name.
func (p *Panel) resolveBranding(ctx *Context, panel *panelProps) error {
	for _, setting := range []struct {
		prop   Prop[string]
		target *string
	}{
		{p.branding.name, &panel.BrandName},
		{p.branding.logo, &panel.BrandLogo},
		{p.branding.darkModeLogo, &panel.DarkModeBrandLogo},
		{p.branding.favicon, &panel.Favicon},
	} {
		value, err := setting.prop.Resolve(ctx)
		if err != nil {
			return err
		}
		if strings.TrimSpace(value) != "" {
			*setting.target = value
		}
	}
	panel.BrandName = cmp.Or(panel.BrandName, config.From(ctx).App.Name)

	return nil
}

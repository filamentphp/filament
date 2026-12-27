package tests

import (
	"testing"

	"go.laravel.com/laraveltest"

	"app/bootstrap"
	"app/database/factories"
	"app/models"
)

func New(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	t.Helper()

	with = append([]laraveltest.Option{
		laraveltest.Env(map[string]string{
			"APP_ENV":                         "testing",
			"APP_DEBUG":                       "true",
			"BCRYPT_ROUNDS":                   "4",
			"BROADCAST_CONNECTION":            "discard",
			"CACHE_STORE":                     "memory",
			"FEATURE_STORE":                   "memory",
			"FILAMENT_DEMO_S3":                "false",
			"FILAMENT_DEMO_SHARED_PROJECT_ID": "0",
			"INERTIA_SSR":                     "false",
			"MAIL_MAILER":                     "log",
			"OTEL_SDK_DISABLED":               "true",
			"QUEUE_CONNECTION":                "sync",
			"SEARCH_ENGINE":                   "database",
			"SESSION_DRIVER":                  "memory",
			"SMS_SENDER":                      "log",
			"WORKFLOW_STORE":                  "memory",
		}),
		laraveltest.RefreshDatabase,
	}, with...)

	return laraveltest.New(t, bootstrap.Options(), with...)
}

func AsAdmin(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	t.Helper()

	client := New(t, with...)
	admin := client.Create(factories.User.State(factories.Admin))

	return client.ActingAs(&admin)
}

func AnotherBrowser(client *laraveltest.Client) *laraveltest.Client {
	return client.NewBrowser().ActingAs(models.CurrentUser(client.Context()))
}

package subjects

import "testing"

func TestDatabaseIdentityFollowsTheLogicalDatabaseAcrossServers(t *testing.T) {
	for writer, want := range map[string]string{
		"postgres://app:old@primary:5432/shop?sslmode=require":   "shop\x00",
		"postgres://app:new@secondary:5433/shop":                 "shop\x00",
		"postgres://app:new@primary:5432/archive":                "archive\x00",
		"postgres://primary/shop?search_path=north,public":       "shop\x00north,public",
		"postgres://primary/shop?search_path=south,public":       "shop\x00south,public",
		"sqlite:storage/shop.sqlite?_pragma=busy_timeout(3000)": "storage/shop.sqlite",
		"sqlite::memory:": ":memory:",
	} {
		got, err := databaseIdentity(writer)
		if err != nil {
			t.Fatal(err)
		}
		if got != want {
			t.Errorf("databaseIdentity(%q) = %q, want %q", writer, got, want)
		}
	}
}

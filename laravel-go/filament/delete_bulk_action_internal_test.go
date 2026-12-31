package filament

import (
	"errors"
	"net/http"
	"testing"

	"go.laravel.com/db"
	"go.laravel.com/web"
)

func TestDeleteBulkActionWithoutFetchingKeepsCommitFailuresUnknown(t *testing.T) {
	query := &db.QueryError{SQL: "delete from projects", Err: errors.New("constraint")}
	for _, test := range []struct {
		name string
		err  error
		want string
	}{
		{"query in the transaction", query, "failed"},
		{"commit", &web.Error{Status: http.StatusInternalServerError, Err: query}, "unknown"},
		{"rollback after a query", errors.Join(query, &web.Error{Status: http.StatusInternalServerError, Err: errors.New("rollback failed")}), "unknown"},
		{"count mismatch", ErrActionFailed, "failed"},
	} {
		if got := deletedKeysStatus(test.err); got != test.want {
			t.Errorf("%s: got %q, want %q", test.name, got, test.want)
		}
	}
}

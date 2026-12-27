package filament_test

import (
	"testing"

	"github.com/filamentphp/filament-laravel-go"
)

func TestHTMLStringSendsTheOriginalMarkupAndItsPlainText(t *testing.T) {
	const markup = `<h2>Bill<em>ing</em></h2><div>A&nbsp; &amp; B<hr>Orders</div>` +
		`<table><tr><th>Plan</th><td>Monthly</td></tr></table>` +
		`<script>ignored</script><style>ignored</style><template><p>ignored</p></template>` +
		`<noscript>ignored</noscript><svg><text>ignored</text></svg><math><mi>ignored</mi></math>` +
		`<ul><li>One</li><li>Two</li></ul><blockquote>Thanks</blockquote><pre>  &#x2713;  </pre>`
	const plain = "Billing A & B Orders Plan Monthly One Two Thanks ✓"

	value := filament.HTMLString(markup)
	if got := value.Plain(); got != plain {
		t.Fatalf("got %q, want %q", got, plain)
	}

	assertJSONEqual(t, value, map[string]string{"html": markup, "plain": plain})
}

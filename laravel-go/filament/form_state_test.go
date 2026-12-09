package filamentlaravel_test

import (
	"context"
	"encoding/json"
	"fmt"
	"math/big"
	"sync"
	"testing"
	"time"

	filamentlaravel "github.com/filamentphp/filament-laravel-go"
	gocmp "github.com/google/go-cmp/cmp"
)

type statePublicValue struct {
	Count int64
	Names []string
}

func stateOwnershipValues() map[string]any {
	return map[string]any{
		"object": map[string]any{"names": []string{"Ada"}},
		"list":   []any{map[string]any{"name": "Ada"}},
		"items": filamentlaravel.Items{
			{Key: "z", Values: map[string]any{"name": "Ada"}},
			{Key: "a", Values: nil},
		},
		"typed":        map[string][]int{"numbers": {1, 2}},
		"nativeStruct": statePublicValue{Count: 7, Names: []string{"Ada"}},
		"native":       int64(42),
		"null":         nil,
		"nilStrings":   []string(nil),
		"emptyStrings": []string{},
		"nilItems":     filamentlaravel.Items(nil),
		"emptyItems":   filamentlaravel.Items{},
	}
}

func mutateStateOwnershipValues(values map[string]any) {
	values["object"].(map[string]any)["names"].([]string)[0] = "changed"
	values["list"].([]any)[0].(map[string]any)["name"] = "changed"
	items := values["items"].(filamentlaravel.Items)
	items[0].Values["name"] = "changed"
	items[0].Key = "changed"
	values["typed"].(map[string][]int)["numbers"][0] = 99
	values["nativeStruct"].(statePublicValue).Names[0] = "changed"
	values["added"] = true
	delete(values, "null")
}

func TestFormStateOwnsConstructorSetGetAndAllValues(t *testing.T) {
	for _, boundary := range []string{"constructor", "set"} {
		t.Run(boundary, func(t *testing.T) {
			input := stateOwnershipValues()
			var state *filamentlaravel.FormState
			if boundary == "constructor" {
				state = filamentlaravel.NewFormState(map[string]any{"bundle": input})
			} else {
				state = filamentlaravel.NewFormState(nil)
				state.Set("bundle", input)
			}
			mutateStateOwnershipValues(input)
			mutateStateOwnershipValues(state.Get("bundle").(map[string]any))
			all := state.All()
			mutateStateOwnershipValues(all["bundle"].(map[string]any))
			delete(all, "bundle")
			if difference := gocmp.Diff(stateOwnershipValues(), state.Get("bundle")); difference != "" {
				t.Fatalf("owned values (-want +got):\n%s", difference)
			}
		})
	}
}

type opaqueStateMoney struct {
	parts map[string]int
}

func (m opaqueStateMoney) MarshalJSON() ([]byte, error) {
	return json.Marshal(m.parts)
}

func TestOpaqueStateValuesEnterSnapshotsAsJSONWithoutChangingNativeContainers(t *testing.T) {
	for _, boundary := range []string{"constructor", "set"} {
		t.Run(boundary, func(t *testing.T) {
			amount := big.NewInt(9007199254740993)
			money := opaqueStateMoney{parts: map[string]int{"cents": 42}}
			input := map[string]any{
				"amount": amount,
				"money":  money,
				"typed":  map[string]opaqueStateMoney{"balance": money},
				"array":  [1]opaqueStateMoney{money},
				"items": filamentlaravel.Items{
					{Key: "z", Values: map[string]any{"money": money}},
					{Key: "a", Values: nil},
				},
				"when": time.Date(2026, time.December, 9, 12, 34, 56, 0, time.FixedZone("local", 3600)),
				"null": (*big.Int)(nil),
			}
			state := filamentlaravel.NewFormState(nil)
			if boundary == "constructor" {
				state = filamentlaravel.NewFormState(map[string]any{"bundle": input})
			} else {
				state.Set("bundle", input)
			}
			amount.SetInt64(99)
			money.parts["cents"] = 99
			if got := state.Get("bundle.amount"); got != json.Number("9007199254740993") {
				t.Fatalf("got %T(%v), want the original exact JSON number 9007199254740993", got, got)
			}
			state.Get("bundle.money").(map[string]any)["cents"] = json.Number("99")
			setting := filamentlaravel.NewProp[string](func(ctx *filamentlaravel.Context) (string, error) {
				ctx.Get("bundle.money").(map[string]any)["cents"] = json.Number("100")
				ctx.Set("bundle.amount", big.NewInt(7))
				return fmt.Sprint(ctx.Get("bundle.amount")), nil
			})
			if got, err := setting.Resolve(&filamentlaravel.Context{Context: context.Background(), State: state}); err != nil || got != "7" {
				t.Fatalf("got %q, %v, want 7, nil", got, err)
			}
			want := map[string]any{
				"amount": json.Number("9007199254740993"),
				"money":  map[string]any{"cents": json.Number("42")},
				"typed":  map[string]any{"balance": map[string]any{"cents": json.Number("42")}},
				"array":  []any{map[string]any{"cents": json.Number("42")}},
				"items": filamentlaravel.Items{
					{Key: "z", Values: map[string]any{"money": map[string]any{"cents": json.Number("42")}}},
					{Key: "a", Values: nil},
				},
				"when": "2026-12-09T12:34:56+01:00",
				"null": nil,
			}
			if difference := gocmp.Diff(want, state.Get("bundle")); difference != "" {
				t.Fatalf("opaque values (-want +got):\n%s", difference)
			}
		})
	}
}

func TestCallbackSnapshotsKeepOrderedItemsAcrossLaterWrites(t *testing.T) {
	state := filamentlaravel.NewFormState(map[string]any{"bundle": stateOwnershipValues()})
	ctx := &filamentlaravel.Context{Context: context.Background(), State: state}
	var retained *filamentlaravel.FormState
	setting := filamentlaravel.NewProp[string](func(here *filamentlaravel.Context) (string, error) {
		retained = here.State
		here.State.Set("bundle.items.z.name", "callback")
		return here.State.String("bundle.items.z.name"), nil
	})
	if got, err := setting.Resolve(ctx); err != nil || got != "callback" {
		t.Fatalf("got %q, %v, want callback, nil", got, err)
	}
	if got := state.String("bundle.items.z.name"); got != "Ada" {
		t.Fatalf("a setting published %q, want Ada", got)
	}
	get := state.Get("bundle.items").(filamentlaravel.Items)
	all := state.All()
	state.Set("bundle.items.z.name", "core")
	state.Set("bundle.items.new.name", "new")
	if got := retained.String("bundle.items.z.name"); got != "callback" {
		t.Fatalf("later writes changed the callback snapshot to %q", got)
	}
	if got := retained.Get("bundle.items").(filamentlaravel.Items); len(got) != 2 || got[0].Key != "z" || got[1].Key != "a" || got[1].Values != nil {
		t.Fatalf("the callback snapshot lost order or nil values: %#v", got)
	}
	if got := state.Get("bundle.items").(filamentlaravel.Items); len(got) != 3 || got[0].Key != "z" || got[1].Key != "a" || got[2].Key != "new" {
		t.Fatalf("writes lost item order: %#v", got)
	}
	if get[0].Values["name"] != "Ada" || all["bundle"].(map[string]any)["items"].(filamentlaravel.Items)[0].Values["name"] != "Ada" {
		t.Fatal("later writes changed retained Get or All values")
	}
	retained.Set("bundle.items.a.name", "retained")
	if got := state.Get("bundle.items.a.name"); got != nil {
		t.Fatalf("a retained callback changed live state to %v", got)
	}
}

func TestIndependentCallbacksCanReadAndChangeTheirSnapshotsConcurrently(t *testing.T) {
	ctx := &filamentlaravel.Context{Context: context.Background(), State: filamentlaravel.NewFormState(map[string]any{"bundle": stateOwnershipValues()})}
	setting := filamentlaravel.NewProp[string](func(here *filamentlaravel.Context) (string, error) {
		mutateStateOwnershipValues(here.Get("bundle").(map[string]any))
		here.Set("bundle.items.z.name", "callback")
		return here.State.String("bundle.items.z.name"), nil
	})
	var waiting sync.WaitGroup
	for range 16 {
		waiting.Go(func() {
			if got, err := setting.Resolve(ctx); err != nil || got != "callback" {
				t.Errorf("got %q, %v, want callback, nil", got, err)
			}
		})
	}
	waiting.Wait()
	if difference := gocmp.Diff(stateOwnershipValues(), ctx.Get("bundle")); difference != "" {
		t.Fatalf("shared source changed (-want +got):\n%s", difference)
	}
}

func TestReadingOneScalarInASettingDoesNotCopyUnrelatedState(t *testing.T) {
	values := map[string]any{"name": "Ada"}
	for index := range 1000 {
		values[fmt.Sprintf("helper%d", index)] = stateOwnershipValues()
	}
	ctx := &filamentlaravel.Context{Context: context.Background(), State: filamentlaravel.NewFormState(values)}
	setting := filamentlaravel.NewProp[string](func(here *filamentlaravel.Context) (string, error) {
		return here.String("name"), nil
	})
	allocations := testing.AllocsPerRun(10, func() {
		if got, err := setting.Resolve(ctx); err != nil || got != "Ada" {
			t.Fatalf("got %q, %v, want Ada, nil", got, err)
		}
	})
	// Thousands of unrelated containers must not allocate for one scalar
	// read. Leave room for changes in context and path bookkeeping.
	if allocations > 100 {
		t.Fatalf("got %.0f allocations per scalar callback, want at most 100", allocations)
	}
}

func TestFormStateJSONKeepsObjectsNullAndSubmissionDTOConversions(t *testing.T) {
	var zero filamentlaravel.FormState
	if raw, err := json.Marshal(&zero); err != nil || string(raw) != "null" || zero.All() != nil {
		t.Fatalf("got zero state %s, %v, want null, nil", raw, err)
	}
	zero.Set("name", "Ada")
	if zero.String("name") != "Ada" {
		t.Fatal("the zero state did not accept a write")
	}
	empty := filamentlaravel.NewFormState(nil)
	if raw, err := json.Marshal(empty); err != nil || string(raw) != "{}" || empty.All() == nil {
		t.Fatalf("got constructed empty state %s, %v, want {}, nil", raw, err)
	}
	if err := json.Unmarshal([]byte("null"), empty); err != nil || empty.All() != nil {
		t.Fatalf("decoding null did not preserve a nil map: %v", err)
	}
	newPage(t, filamentlaravel.NewText("outside").Content(func(ctx *filamentlaravel.Context) (string, error) {
		if ctx.State == nil || ctx.State.All() == nil || len(ctx.State.All()) != 0 {
			t.Fatal("a callback outside a form did not receive an empty state object")
		}
		raw, err := json.Marshal(ctx.State)
		return string(raw), err
	})).Get(editPage).AssertOK().AssertProp("page.schema.0.props.content", "{}")

	state := filamentlaravel.NewFormState(map[string]any{
		"native": int64(42), "null": nil,
		"items": filamentlaravel.Items{{Key: "z", Values: map[string]any{"name": "Ada"}}, {Key: "a", Values: nil}},
	})
	raw, err := json.Marshal(state)
	if err != nil {
		t.Fatal(err)
	}
	if string(raw) != `{"items":{"z":{"name":"Ada"},"a":{}},"native":42,"null":null}` {
		t.Fatalf("unexpected state JSON: %s", raw)
	}
	var decoded filamentlaravel.FormState
	if err := json.Unmarshal(raw, &decoded); err != nil {
		t.Fatal(err)
	}
	if got := decoded.Get("native"); got != float64(42) {
		t.Fatalf("got %T(%v), want float64(42) as with a map DTO", got, got)
	}
	if _, present := decoded.All()["null"]; !present {
		t.Fatal("decoding lost explicit null")
	}
	if _, present := decoded.All()["absent"]; present {
		t.Fatal("decoding introduced an absent key")
	}
	if got := state.Get("native"); got != int64(42) {
		t.Fatalf("encoding changed the original native scalar to %T(%v)", got, got)
	}
	var submitted *filamentlaravel.FormState
	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		SubmitUsing(func(_ *filamentlaravel.Context, values *filamentlaravel.FormState) error {
			submitted = values
			return nil
		}).Schema([]filamentlaravel.Component{filamentlaravel.NewTextInput("name")}))
	assertSubmitted(t, submit(client, map[string]any{"name": "Ada"}))
	if submitted == nil || submitted.String("name") != "Ada" {
		t.Fatal("an opaque state submission DTO did not decode")
	}
}

type cyclicStateValue struct {
	Next   *cyclicStateValue
	Amount *big.Int
}

func TestInvalidStateValuesReachJSONErrorsWithoutPanicking(t *testing.T) {
	values := map[string]any{}
	values["invalid"] = values
	cyclic := &cyclicStateValue{Amount: big.NewInt(42)}
	cyclic.Next = cyclic
	for name, values := range map[string]map[string]any{
		"map":         values,
		"typed cycle": {"invalid": cyclic},
		"unsupported field": {"invalid": struct {
			Amount   *big.Int
			Callback func()
		}{Amount: big.NewInt(42), Callback: func() {}}},
	} {
		t.Run(name, func(t *testing.T) {
			state := filamentlaravel.NewFormState(values)
			state.Set("other", values)
			if _, err := json.Marshal(state); err == nil {
				t.Fatal("invalid state encoded without an error")
			}
			if _, err := json.Marshal(state.Get("invalid")); err == nil {
				t.Fatal("an invalid Get value encoded without an error")
			}
			if _, err := json.Marshal(state.All()); err == nil {
				t.Fatal("an invalid All snapshot encoded without an error")
			}
			client := newRawInputPage(t, filamentlaravel.NewForm("form").Schema([]filamentlaravel.Component{
				newStateValueField("value").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Set("value", values)
					return nil
				}),
			}))
			client.PostJSON(methodsURL, update("value", map[string]any{"value": nil})).AssertStatus(500)
		})
	}
}

type stateValueField struct {
	filamentlaravel.FieldBase[*stateValueField]
}

var _ filamentlaravel.Field = (*stateValueField)(nil)

func newStateValueField(name string) *stateValueField {
	field := &stateValueField{}
	field.FieldBase = filamentlaravel.NewFieldBase(field, "state-value", name)
	return field
}

func (*stateValueField) Props(*filamentlaravel.Context, filamentlaravel.ResolvedField) (any, error) {
	return map[string]any{}, nil
}

func TestScopedHooksShareExplicitWritesButNotMutableInputsOldValuesOrSettings(t *testing.T) {
	var retained *filamentlaravel.FormState
	setting := filamentlaravel.NewProp[string](func(ctx *filamentlaravel.Context) (string, error) {
		ctx.Set("marker", "setting")
		retained = ctx.State
		return ctx.String("marker"), nil
	})
	client := newRawInputPage(t, filamentlaravel.NewForm("form").
		FillUsing(func(*filamentlaravel.Context) (any, error) {
			return map[string]any{"scope": map[string]any{"locked": "protected"}}, nil
		}).
		Schema([]filamentlaravel.Component{
			filamentlaravel.NewTextInput("root"),
			filamentlaravel.NewTextInput("summary"),
			filamentlaravel.NewSection("Scoped").StatePath("scope").Schema([]filamentlaravel.Component{
				newStateValueField("value").Key("first").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					ctx.Get("value").(map[string]any)["name"] = "get mutation"
					ctx.State.All()["scope"].(map[string]any)["value"].(map[string]any)["name"] = "all mutation"
					input := []string{"kept"}
					ctx.Set("list", input)
					input[0] = "input mutation"
					ctx.Set("from_old", ctx.Old)
					ctx.Old.(map[string]any)["name"] = "old mutation"
					copied := *ctx
					copied.Set("marker", "hook")
					if got, err := setting.Resolve(ctx); err != nil || got != "setting" {
						t.Fatalf("got %q, %v, want setting, nil", got, err)
					}
					ctx.Set("value.name", "published")
					ctx.Set("locked", "not permitted")
					ctx.State.Set("root", "absolute")
					ctx.Set("/summary", "root relative")
					return nil
				}),
				newStateValueField("value").Key("second").AfterStateUpdated(func(ctx *filamentlaravel.Context) error {
					if got := ctx.Old.(map[string]any)["name"]; got != "old" {
						t.Errorf("a sibling hook changed Old to %v", got)
					}
					if got := ctx.Get("value").(map[string]any)["name"]; got != "published" {
						t.Errorf("got %v, want the earlier hook's explicit write", got)
					}
					if got := ctx.String("marker"); got != "hook" {
						t.Errorf("got %q, want hook, not a setting write", got)
					}
					if got := ctx.Get("list"); !gocmp.Equal(got, []string{"kept"}) {
						t.Errorf("got %#v, want the detached native []string input", got)
					}
					return nil
				}),
				newStateValueField("from_old"),
				newStateValueField("list"),
				filamentlaravel.NewTextInput("marker"),
				filamentlaravel.NewTextInput("locked").Disabled(true),
			}),
		}))
	client.PostJSON(methodsURL, map[string]any{
		"component": "form", "method": "afterStateUpdated", "updated": []string{"scope.value"},
		"state": map[string]any{"root": "", "summary": "", "scope.value": map[string]any{"name": "new"}, "scope.locked": "forged"},
		"old":   map[string]any{"scope.value": map[string]any{"name": "old"}},
	}).AssertOK().AssertJSONPath("state", map[string]any{
		"root": "absolute", "summary": "root relative", "scope.value": map[string]any{"name": "published"},
		"scope.from_old": map[string]any{"name": "old"}, "scope.list": []string{"kept"}, "scope.marker": "hook",
	})
	if retained == nil || retained.String("scope.marker") != "setting" || retained.String("scope.value.name") != "new" {
		t.Fatalf("later hook or core writes changed a retained setting snapshot: %v", retained)
	}
}

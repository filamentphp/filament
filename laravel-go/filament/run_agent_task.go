package filament

import (
	"context"
	"encoding/json"
	"encoding/json/jsontext"
	"errors"
	"maps"
	"reflect"
	"slices"
	"strings"
	"unicode/utf8"

	laravel "go.laravel.com"
	"go.laravel.com/ai"
	"go.laravel.com/auth"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/lang"

	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

var errTaskChanged = errors.New("filament: agent task changed")

type runAgentTask struct{ Payload string }

type taskJob struct {
	ID, Directory, Owner string
	Run                  int64
}

func (t *agentThread) taskJob() taskJob {
	return taskJob{ID: t.ID, Directory: t.Task.Directory, Owner: t.Owner, Run: t.Task.Run}
}

func (j taskJob) query() *db.Query {
	// tenantquery:allow db.Table: Bound to the authenticated conversation or its encrypted queue job.
	return db.Table(agentConversationsTable).WhereEq("id", j.ID).WhereEq("directory", j.Directory).WhereEq("owner", j.Owner)
}

func (j taskJob) load(ctx context.Context) (*agentThread, error) {
	row, err := j.query().Select("id", "context", "revision").First[agentRow](db.Writer(ctx))
	if err != nil {
		return nil, err
	}
	var thread agentThread
	if err := json.Unmarshal([]byte(row.Context), &thread); err != nil {
		return nil, err
	}
	if thread.Task == nil || thread.taskJob() != j || thread.Task.Revision != row.Revision {
		return nil, errTaskChanged
	}

	return &thread, nil
}

func (j runAgentTask) Handle(ctx context.Context) error {
	job, err := crypt.Decrypt[taskJob](ctx, j.Payload)
	if err != nil {
		return err
	}
	ctx = db.Writer(ctx)
	thread, err := job.load(ctx)
	if errors.Is(err, errTaskChanged) || err == nil && (thread.Task.Status != "queued" || thread.Task.Revision != job.Run) {
		return nil
	}
	if err != nil {
		return err
	}
	// Only one delivery can claim this run, even after the next answer is queued.
	if err := thread.saveTask(ctx, "running"); err != nil {
		if errors.Is(err, errTaskChanged) {
			return nil
		}

		return err
	}
	if err := thread.runTask(lang.WithLocale(ctx, thread.Task.Locale)); err != nil {
		if !errors.Is(err, errTaskChanged) {
			laravel.Report(ctx, err)
		}

		return job.finish(context.WithoutCancel(ctx), false)
	}

	return nil
}

func (j runAgentTask) Failed(ctx context.Context, _ error) error {
	job, err := crypt.Decrypt[taskJob](ctx, j.Payload)
	if err != nil {
		return err
	}

	return job.finish(ctx, true)
}

// Only a worker that ended its own run confirms a requested stop.
func (j taskJob) finish(ctx context.Context, failed bool) error {
	// Never publish a partially checked answer, or lose an operation already claimed.
	thread, err := j.load(ctx)
	if errors.Is(err, errTaskChanged) {
		return nil
	}
	if err != nil {
		return err
	}
	switch status := thread.Task.Status; {
	case status == "cancelling" && !failed:
		return thread.saveTask(ctx, "stopped")
	case status == "cancelling", status == "queued", status == "running":
		return thread.saveTask(ctx, "failed")
	}

	return nil
}

func (t *agentThread) taskSource(ctx context.Context) (*agentSource, error) {
	task := t.Task
	if active, err := t.taskJob().query().WhereEq("revision", task.Revision).Exists(ctx); err != nil || !active {
		return nil, cmpError(err, errTaskChanged)
	}
	identity := ActionReceiptIdentity{Panel: task.Panel, RequesterType: task.UserType, RequesterID: task.UserID}
	panel, request, _, err := queuedPage(ctx, identity, task.Tenant, "", t.Locations[0].Query)
	if err != nil {
		return nil, err
	}
	login, ok := panel.auth.(agentLogin)
	if !ok || agentHash(login.agentIdentity(request)) != t.Owner {
		return nil, auth.DenyAsNotFound()
	}
	conversations := agentConversations{ctx: panel.withMemo(request, nil), panel: panel, owner: t.Owner, userID: task.UserID}
	sources, err := conversations.sources(t)
	if err != nil || sources == nil {
		return nil, cmpError(err, auth.DenyAsNotFound())
	}
	directory, err := sources[0].tasks.ctx.CollaborationDirectory()
	if err != nil || directory != task.Directory {
		return nil, cmpError(err, auth.DenyAsNotFound())
	}

	return sources[0], nil
}

func (t *agentThread) runTask(ctx context.Context) error {
	status, err := t.pauseTask(ctx)
	if err != nil {
		return err
	}
	// Allow one reconsideration if the record changes during inference.
	for step := 0; status == "" && step < 2; step++ {
		source, err := t.taskSource(ctx)
		if err != nil {
			return err
		}
		if err := t.promptTask(ctx, source); err != nil {
			return err
		}
		status, err = t.pauseTask(ctx)
		if err != nil {
			return err
		}
		if status == "" && len(t.Task.Replies) == 0 {
			status = "completed"
		}
	}
	if status == "" {
		status = "failed"
	}
	if _, err := t.taskSource(ctx); err != nil {
		return err
	}

	return t.saveTask(ctx, status)
}

func taskArguments(raw jsontext.Value) (map[string]string, error) {
	var arguments map[string]string
	if !raw.IsValid() || json.Unmarshal(raw, &arguments) != nil || arguments == nil {
		return nil, errAgentToolUnavailable
	}

	return arguments, nil
}

func (t *agentThread) pauseTask(ctx context.Context) (string, error) {
	task := t.Task
	for len(task.Pending) > 0 {
		source, err := t.taskSource(ctx)
		if err != nil {
			return "", err
		}
		call := task.Pending[0]
		arguments, err := taskArguments(call.Arguments)
		if err != nil {
			return "", err
		}
		if call.ToolName == "askUser" {
			question := arguments["question"]
			if len(arguments) != 1 || strings.TrimSpace(question) == "" || utf8.RuneCountInString(question) > 8000 {
				return "", errAgentToolUnavailable
			}
			task.Questions = append(task.Questions, taskQuestion{Question: question})
			task.Assignee = t.Owner

			return "waiting", nil
		}
		name, input := arguments["action"], arguments["input"]
		if call.ToolName != "requestAction" || len(arguments) != 2 || !slices.Contains(task.Actions, name) || input == "" {
			return "", errAgentToolUnavailable
		}
		status, outcome, err := t.requestAction(source, name, input)
		if rejectedStaleRecord(err) {
			outcome = localization.Get(ctx, "filament-panels::agent.task.tools.stale")
		} else if status != "" || err != nil {
			return status, err
		}
		task.reply("outcome", outcome)
		task.Confirmation, task.Decision, task.Approval = nil, "", ""
	}

	return "", nil
}

// The SDK resumes the exact pending calls. Their handlers only return previously authorized replies.
func (t *agentTask) tool(name, description string, properties map[string]any) ai.Tool {
	schema := ai.Schema{Raw: map[string]any{
		"type": "object", "properties": properties, "required": slices.Sorted(maps.Keys(properties)), "additionalProperties": false,
	}}

	return ai.Dynamic(name, description, schema, func(ctx context.Context, raw jsontext.Value) (any, error) {
		call, ok := ai.ToolContextFrom(ctx)
		reply, found := t.Replies[call.CallID]
		if !ok || !found || reply.Call.ToolName != name || call.ToolName != name {
			return nil, errAgentToolUnavailable
		}
		actual, err := taskArguments(raw)
		expected, originalErr := taskArguments(reply.Call.Arguments)
		if err != nil || originalErr != nil || !maps.Equal(actual, expected) {
			return nil, errAgentToolUnavailable
		}

		return reply.Output, nil
	}).NeedsApproval()
}

func (t *agentThread) promptTask(ctx context.Context, source *agentSource) error {
	task := t.Task
	here := source.tasks.ctx
	tools := []ai.Tool{task.tool("askUser", localization.Get(ctx, "filament-panels::agent.task.tools.ask_user"), map[string]any{"question": map[string]any{"type": "string"}})}
	var access []agentAccess
	for _, key := range t.Choices {
		choice, _ := source.choice(key)
		if choice.Kind == "tool" {
			// The tool behind a choice can change after delegation, and a task never saves records.
			if choice.Changes || source.tools[key].Spec().Kind != ai.ToolKindFunction {
				return errAgentToolUnavailable
			}
			tools = append(tools, source.tools[key])
		} else {
			access = append(access, agentAccess{location: t.Locations[0], choice: choice})
		}
	}
	read := agentReadContext(ctx, t.Origin, access, func(item *agentAccess) (any, error) {
		current, err := t.taskSource(ctx)
		if err != nil {
			return nil, err
		}

		return current.values[item.choice.Key], nil
	})
	if read != nil {
		tools = append(tools, read)
	}
	snapshot, err := t.snapshot(source)
	if err != nil {
		return err
	}
	if task.Snapshot != "" && task.Snapshot != snapshot {
		for _, reply := range task.Replies {
			if reply.Call.ToolName == "askUser" {
				reply.Output["warning"] = localization.Get(ctx, "filament-panels::agent.task.tools.stale")
			}
		}
	}
	task.Snapshot = snapshot
	owner := ai.Owner{UserID: task.UserID}
	advisor := source.agent.advisor
	pending := advisor.Prompt(task.Request).ForUser(owner)
	resumeTools := slices.Clone(tools)
	if t.SDK != "" {
		decisions := ai.NewDecisions()
		for id, reply := range task.Replies {
			decisions = decisions.Approve(id)
			if reply.Call.ToolName == "requestAction" && len(resumeTools) == len(tools) {
				// An action may have disabled itself. Only return its recorded outcome,
				// without offering the action to the model again.
				resumeTools = append(resumeTools, task.tool("requestAction", localization.Get(ctx, "filament-panels::agent.task.tools.request_action", "inputs", "{}"), map[string]any{
					"action": map[string]any{"type": "string"}, "input": map[string]any{"type": "string"},
				}))
			}
		}
		// Resumed calls use the SDK's configured tools before the first step hook.
		pending = advisor.Resume(ai.ConversationID(t.SDK), decisions, owner).Tools(resumeTools...)
	}
	restrict := func(_ context.Context, step *ai.PendingStep) error {
		current, err := t.taskSource(ctx)
		if err != nil {
			return err
		}
		if !withoutTargetOptions(reflect.ValueOf(step.Provider), 0) {
			return errAgentToolUnavailable
		}
		step.ProviderOptions = nil
		step.Tools = slices.Clone(tools)
		if allowed := current.tasks.allowedActions(task.Actions); len(allowed) > 0 {
			inputs := map[string]any{}
			for _, name := range allowed {
				inputs[name] = current.tasks.actions[name].template.inputJSONSchema()
			}
			encoded, err := json.Marshal(inputs)
			if err != nil {
				return err
			}
			step.Tools = append(step.Tools, task.tool("requestAction", localization.Get(ctx, "filament-panels::agent.task.tools.request_action", "inputs", string(encoded)), map[string]any{
				"action": map[string]any{"type": "string", "enum": allowed}, "input": map[string]any{"type": "string"},
			}))
		}

		return nil
	}
	pending = guardAgentTurn(pending, restrict, func(toolCtx context.Context, call ai.ToolCall, next ai.NextTool) (ai.ToolResult, error) {
		if !slices.ContainsFunc(resumeTools, func(tool ai.Tool) bool { return tool.Spec().Name == call.Name }) {
			return ai.ToolResult{}, errAgentToolUnavailable
		}
		if call.Name == readContextName {
			// The reader resolves the requester and reads the value from that same source.
			return next(toolCtx, call)
		}
		current, err := t.taskSource(ctx)
		if err != nil {
			return ai.ToolResult{}, errAgentToolUnavailable
		}
		for _, key := range t.Choices {
			tool := source.tools[key]
			if tool == nil || tool.Spec().Name != call.Name {
				continue
			}
			// The SDK has already bound the tool. A factory, or a resource tool, may have
			// closed over the original role, so a new execution context alone cannot make it safe.
			login := memoOf(here).panel.auth
			contextual := source.agent.dynamicTools || source.agent.resources != nil
			if reflect.TypeOf(current.tools[key]) != reflect.TypeOf(tool) || contextual && !reflect.DeepEqual(login.currentUser(here), login.currentUser(current.tasks.ctx)) {
				return ai.ToolResult{}, errAgentToolUnavailable
			}
		}

		return next(current.tasks.current.as(toolCtx), call)
	})
	response, err := pending.Run(here)
	if err != nil {
		return err
	}
	if response == nil || response.ConversationID == "" || t.SDK != "" && string(response.ConversationID) != t.SDK || slices.ContainsFunc(response.ToolResults, func(result ai.ToolResult) bool { return result.IsError }) {
		return errAgentToolUnavailable
	}
	t.SDK = string(response.ConversationID)
	task.Replies = map[string]taskReply{}
	if response.AwaitingApproval() {
		seen := map[string]bool{}
		for _, call := range response.PendingApprovals {
			if strings.TrimSpace(call.CallID) == "" || call.CallID == "*" || seen[call.CallID] || (call.ToolName != "askUser" && call.ToolName != "requestAction") {
				return errAgentToolUnavailable
			}
			seen[call.CallID] = true
		}
		task.Pending = response.PendingApprovals

		return nil
	}
	if response.StoppedBy != ai.StoppedNatural || response.FinishReason != ai.FinishStop || strings.TrimSpace(response.Text) == "" || len(response.PendingApprovals) != 0 {
		return errAgentToolUnavailable
	}
	task.Result = response.Text

	return nil
}

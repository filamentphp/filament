package filament

import (
	"cmp"
	"context"
	"encoding/json"
	"encoding/json/jsontext"
	"errors"
	"maps"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"
	"uuid"

	laravel "go.laravel.com"
	"go.laravel.com/ai"
	"go.laravel.com/crypt"
	"go.laravel.com/db"
	"go.laravel.com/lang"
	"go.laravel.com/queue"

	"github.com/filamentphp/filament-laravel-go/internal/inbox"
	"github.com/filamentphp/filament-laravel-go/internal/localization"
)

type taskProps struct {
	Actions  []taskActionProps   `json:"actions"`
	Audience *agentAudienceProps `json:"audience,omitempty"`
}

type taskActionProps struct {
	Key   string `json:"key"`
	Label string `json:"label"`
}

type taskSource struct {
	*resolvedAgent
	participants agentMembers
	offered      []taskActionProps
	actions      map[string]registeredAction
	outcomes     map[string]string
}

func (r *resolvedAgent) taskSource() (*taskSource, error) {
	if enabled, err := resolveAgentSetting(r.ctx, r.agent.tasks); err != nil || !enabled {
		return nil, err
	}
	participants, err := r.participants(r.agent.taskAudience)
	if err != nil {
		return nil, err
	}
	source := &taskSource{resolvedAgent: r, participants: participants, offered: []taskActionProps{}, actions: map[string]registeredAction{}}
	if r.record == nil {
		return source, nil
	}
	names, err := resolveAgentSetting(r.ctx, r.agent.taskActions)
	if err != nil {
		return nil, err
	}
	for _, name := range names {
		if strings.TrimSpace(name) == "" {
			return nil, errors.New("filament: a task action needs a nonblank name")
		}
		if _, seen := source.actions[name]; seen {
			continue
		}
		action, err := source.resolveAction(name, nil)
		if err != nil {
			return nil, err
		}
		if action.template != nil {
			label, err := source.label(name)
			if err != nil {
				return nil, err
			}
			source.offered = append(source.offered, taskActionProps{Key: name, Label: label})
			source.actions[name] = action
		}
	}

	return source, nil
}

// The label for text the server renders, or the name when only the browser can evaluate it
// or the action is no longer registered.
func (s *taskSource) label(name string) (string, error) {
	template := s.registeredAction(name).template
	if template == nil || template.label == nil {
		return name, nil
	}
	value, expression, err := template.label.resolveProp(s.ctx)
	if err != nil {
		return "", err
	}
	if label, ok := value.(string); ok && expression == nil {
		return label, nil
	}

	return name, nil
}

func (s *taskSource) permits(thread *agentThread) bool {
	if len(thread.Readers) > 0 && (len(thread.Choices) > 0 || len(thread.Task.Actions) > 0) {
		return false
	}
	// A question or answer can repeat any outcome already sent to the SDK.
	// A reserved ID alone has no outcome and must not prevent cancellation.
	for _, operation := range thread.Task.Operations {
		if operation.Reserved {
			continue
		}
		outcome := s.outcome(operation)
		if outcome == "" {
			return false
		}
		if s.outcomes == nil {
			s.outcomes = map[string]string{}
		}
		s.outcomes[operation.RequestID] = outcome
	}

	return true
}

func (s *taskSource) outcome(operation taskOperation) string {
	action := s.registeredAction(operation.Action)
	if action.binding == nil || action.binding.task == nil {
		return ""
	}
	receipt, err := action.binding.task.result(s.ctx, operation.RequestID)
	if err != nil {
		return ""
	}

	return receipt.Outcome
}

func (s *taskSource) allowedActions(selected []string) []string {
	return slices.DeleteFunc(slices.Clone(selected), func(name string) bool {
		_, offered := s.actions[name]
		return !offered
	})
}

func (s *taskSource) member(hash string) *agentMember {
	if s.current.hash == hash {
		return s.current
	}

	return s.participants.find(hash)
}

// A task is a separate conversation. Never serialize its SDK state or queue identity to the panel.
type agentTask struct {
	Directory, Panel, Tenant, Locale, UserType, UserID string
	Request, Status, Result                            string
	Revision, Run                                      int64
	Actions                                            []string
	Questions                                          []taskQuestion
	Assignee                                           string
	Pending                                            []ai.PendingApproval
	Replies                                            map[string]taskReply
	Snapshot                                           string
	Confirmation                                       *taskConfirmation
	Decision, Approval                                 string
	Operations                                         []taskOperation
}

type taskQuestion struct {
	Question   string `json:"question"`
	Answer     string `json:"answer,omitempty"`
	AnsweredBy string `json:"answeredBy,omitempty"`
}

type taskOperation struct {
	Action, RequestID string
	Reserved          bool
}

type taskReply struct {
	Call   ai.PendingApproval
	Output map[string]string
}

func (c *agentConversations) delegate(input agentInput) (any, error) {
	source := c.current
	if source.tasks == nil {
		return nil, c.status(http.StatusConflict)
	}
	location := source.location
	location.Used = input.choices
	thread := &agentThread{
		ID: uuid.NewV7().String(), Origin: source.key, Locations: []*agentLocation{&location}, Owner: c.owner, Choices: input.choices,
		Task: &agentTask{
			Directory: c.directory, Panel: c.panel.id, Tenant: memoOf(c.ctx).request.PathValue("tenant"), Locale: lang.Locale(c.ctx),
			UserType: receiptModelTable(c.panel.auth.currentUser(c.ctx)), UserID: c.userID,
			Request: input.question, Actions: input.actions, Questions: []taskQuestion{}, Replies: map[string]taskReply{},
		},
	}
	if input.hasAudience {
		audience := c.props().Source.Tasks.Audience
		if audience == nil || input.audience != audience.Key {
			return nil, c.status(http.StatusConflict)
		}
		thread.Readers = source.tasks.participants.hashes()
	}
	if !source.tasks.permits(thread) || len(source.tasks.allowedActions(input.actions)) != len(input.actions) {
		return nil, c.status(http.StatusUnprocessableEntity)
	}
	for _, key := range input.choices {
		choice, ok := source.choice(key)
		// Tasks run without anyone to confirm a change, so tools that save records stay with conversations.
		if !ok || choice.Kind == "draft" || choice.Kind == "table" || choice.Changes || (choice.Kind == "tool" && source.tools[key].Spec().Kind != ai.ToolKindFunction) {
			return nil, c.status(http.StatusUnprocessableEntity)
		}
	}
	data, err := thread.taskData("queued")
	if err != nil {
		return nil, err
	}
	if err := c.insert(thread, data); err != nil {
		return nil, err
	}

	return c.dispatchTask(thread)
}

func (t *agentThread) taskData(status string) (db.Values, error) {
	t.Task.Status = status
	t.Task.Revision++
	if status == "queued" {
		t.Task.Run = t.Task.Revision
	}
	data, err := json.Marshal(t)
	if err != nil {
		return nil, err
	}

	return db.Values{"context": string(data), "revision": t.Task.Revision, "updated_at": time.Now().UnixMicro()}, nil
}

func (t *agentThread) saveTask(ctx context.Context, status string) error {
	previous := t.Task.Revision
	data, err := t.taskData(status)
	if err != nil {
		return err
	}
	updated, err := t.taskJob().query().WhereEq("revision", previous).Update(ctx, data)
	if err != nil {
		return err
	}
	if updated != 1 {
		return errTaskChanged
	}

	return nil
}

func (c *agentConversations) dispatchTask(thread *agentThread) (any, error) {
	job := thread.taskJob()
	payload, err := crypt.Encrypt(c.ctx, job)
	if err == nil {
		_, err = queue.Dispatch(c.ctx, runAgentTask{Payload: payload})
	}
	if err != nil {
		laravel.Report(c.ctx, err)
		if err := thread.saveTask(c.ctx, "failed"); err != nil && !errors.Is(err, errTaskChanged) {
			return nil, err
		}
	}

	// A synchronous queue may already have paused or completed the task.
	return c.handle("open", map[string]any{"id": thread.ID})
}

func (c *agentConversations) respond(thread *agentThread, revision int64, source *agentSource, method string, input agentInput, arguments map[string]any) (any, error) {
	task := thread.Task
	if revision != task.Revision || method == "send" {
		return nil, c.status(http.StatusConflict)
	}
	if method == "open" {
		return c.presentTask(thread, source)
	}
	if input.revision != revision {
		return nil, c.status(http.StatusConflict)
	}
	if c.owner != thread.Owner && (method != "answer" || task.Assignee != c.owner) {
		return nil, c.status(http.StatusForbidden)
	}
	status := "queued"
	switch method {
	case "cancel":
		switch task.Status {
		case "running":
			status = "cancelling"
		case "queued", "waiting", "confirming", "review":
			status = "stopped"
		default:
			return nil, c.status(http.StatusConflict)
		}
	case "assign":
		assignee, _ := arguments["assignee"].(string)
		if task.Status != "waiting" || !slices.Contains(thread.Readers, assignee) {
			return nil, c.status(http.StatusConflict)
		}
		task.Assignee, status = assignee, "waiting"
	case "answer":
		if task.Status != "waiting" || task.Assignee != c.owner {
			return nil, c.status(http.StatusConflict)
		}
		answer, _ := arguments["answer"].(string)
		if strings.TrimSpace(answer) == "" || utf8.RuneCountInString(answer) > 8000 {
			return nil, c.status(http.StatusUnprocessableEntity)
		}
		question := &task.Questions[len(task.Questions)-1]
		question.Answer, question.AnsweredBy = answer, source.tasks.current.name
		task.reply("answer", answer)
		task.Assignee = ""
	case "confirm", "decline", "resume":
		if method == "resume" && task.Status != "review" || method != "resume" && task.Status != "confirming" {
			return nil, c.status(http.StatusConflict)
		}
		task.Decision = method
	default:
		return nil, c.status(http.StatusNotFound)
	}
	if err := thread.saveTask(c.ctx, status); err != nil {
		if errors.Is(err, errTaskChanged) {
			return nil, c.status(http.StatusConflict)
		}

		return nil, err
	}
	if status == "queued" {
		return c.dispatchTask(thread)
	}

	return c.presentTask(thread, source)
}

// proposalResume reports whether the task resumes to learn how its stored proposal's review ended.
func (t *agentTask) proposalResume() bool {
	return t.Decision == "resume" && t.Approval != "" && t.Confirmation != nil && t.Confirmation.Proposal
}

func (t *agentTask) reply(key, value string) {
	call := t.Pending[0]
	t.Replies[call.CallID] = taskReply{Call: call, Output: map[string]string{key: value}}
	t.Pending = t.Pending[1:]
}

func (c *agentConversations) presentTask(thread *agentThread, source *agentSource) (map[string]any, error) {
	task, current := thread.Task, source.tasks
	operations := []map[string]string{}
	for _, operation := range task.Operations {
		outcome := current.outcomes[operation.RequestID]
		if operation.Reserved {
			outcome = cmp.Or(current.outcome(operation), "unavailable")
		}
		label, err := current.label(operation.Action)
		if err != nil {
			return nil, err
		}
		operations = append(operations, map[string]string{"action": label, "outcome": outcome})
	}
	props := map[string]any{
		"status": task.Status, "request": task.Request, "requester": current.member(thread.Owner).name,
		"questions": task.Questions, "operations": operations,
	}
	if task.Status == "waiting" {
		props["assignee"] = current.member(task.Assignee).name
		if task.Assignee == c.owner {
			props["canAnswer"] = true
		}
		if len(thread.Readers) > 0 && thread.Owner == c.owner {
			var assignees []map[string]string
			for _, member := range current.participants {
				if member.hash != task.Assignee {
					assignees = append(assignees, map[string]string{"key": member.hash, "name": member.name})
				}
			}
			props["assignees"] = assignees
		}
	}
	if change := task.Confirmation; change != nil && (task.Status == "confirming" || task.Status == "review") {
		input, err := current.confirmationInput(change)
		if err != nil {
			return nil, err
		}
		label, err := current.label(change.Action)
		if err != nil {
			return nil, err
		}
		_, available := current.actions[change.Action]
		confirmation := map[string]any{"action": label, "target": change.Target, "input": input, "available": available}
		if change.Proposal {
			confirmation["proposal"] = true
		}
		props["confirmation"] = confirmation
	}
	if task.Status == "completed" {
		props["result"] = task.Result
	}
	result := map[string]any{"id": thread.ID, "revision": task.Revision, "origin": thread.Origin, "title": source.title, "attached": []any{}, "messages": []any{}, "task": props}
	if len(thread.Readers) > 0 {
		result["audience"], result["readOnly"] = c.readerNames(current.participants), c.owner != thread.Owner
	}

	return result, nil
}

// Each field is labelled as the action's form shows it, in the form's order. A string is shown as is,
// and any other value as its exact JSON, so the browser cannot round a large integer.
func (s *taskSource) confirmationInput(change *taskConfirmation) ([]map[string]string, error) {
	var values map[string]jsontext.Value
	if err := json.Unmarshal(change.Input, &values); err != nil {
		return nil, err
	}
	var fields []Field
	if template := s.registeredAction(change.Action).template; template != nil {
		if schema := template.getActionSchema(); schema != nil && !schema.dynamic() {
			fields = inputFields(schema.value)
		}
	}
	labels := map[string]string{}
	names := []string{}
	for _, field := range fields {
		name := field.base().name
		if _, submitted := values[name]; !submitted || slices.Contains(names, name) {
			continue
		}
		label, err := field.base().label.resolve(s.ctx, nil)
		if err != nil {
			return nil, err
		}
		labels[name] = label
		names = append(names, name)
	}
	for _, name := range slices.Sorted(maps.Keys(values)) {
		if !slices.Contains(names, name) {
			names = append(names, name)
		}
	}
	input := []map[string]string{}
	for _, name := range names {
		value := string(values[name])
		if values[name].Kind() == '"' {
			if err := json.Unmarshal(values[name], &value); err != nil {
				return nil, err
			}
		}
		input = append(input, map[string]string{"label": cmp.Or(labels[name], name), "value": value})
	}

	return input, nil
}

// reviewDecision returns the decision on a review's round, "pending" while the requester waits for
// it, or "" when the round can't be read or was superseded, which still lets the owner resume the task.
// A review is outstanding for the requester only once it has a decision.
func (s *taskSource) reviewDecision(task *agentTask) string {
	if task.Confirmation == nil || task.Approval == "" {
		return ""
	}
	approvals := s.registeredAction(task.Confirmation.Action).approvals
	if approvals == nil || approvals.bound == nil {
		return ""
	}
	row, err := approvals.bound.rounds.get(s.ctx, task.Approval, false)
	if err != nil {
		return ""
	}
	if owner, err := isRequester(s.ctx, row); err != nil || !owner || row.Origin != approvalOrigin(s.ctx) || row.SupersededAt != nil {
		return ""
	}
	if row.Decision == nil {
		return "pending"
	}

	return *row.Decision
}

// OutstandingAgentTasks is internal to the agents inbox source.
func (c *Context) OutstandingAgentTasks(add func(inbox.Task)) error {
	memo := memoOf(c)
	if memo == nil || memo.panel == nil || memo.page == nil {
		return nil
	}
	conversations, err := memo.panel.agentStore(c.Context, memo.page)
	if err != nil || conversations == nil {
		return err
	}
	query := conversations.query(true).Select("id", "context", "revision").OrderByDesc("updated_at").OrderByDesc("id")
	for rows, err := range query.Chunk[agentRow](c, agentConversationsPerPage) {
		if err != nil {
			return err
		}
		for _, row := range rows {
			var thread agentThread
			if err := json.Unmarshal([]byte(row.Context), &thread); err != nil {
				return err
			}
			task := thread.Task
			if task == nil || !slices.Contains([]string{"waiting", "confirming", "review"}, task.Status) {
				continue
			}
			sources, err := conversations.sources(&thread)
			if err != nil {
				return err
			}
			if sources == nil {
				continue
			}
			tasks := sources[0].tasks
			var decision string
			if task.Status == "review" {
				decision = tasks.reviewDecision(task)
			}
			// The reviewer sees the approval in their own inbox, so the requester only needs the item once it has a decision.
			if decision == "pending" {
				continue
			}
			assignee := tasks.member(cmp.Or(task.Assignee, thread.Owner))
			id, revision := thread.ID, task.Revision
			item := inbox.Task{
				ID: id, Revision: revision, Assignee: assignee.id, AssigneeName: assignee.name, Mine: assignee.hash == conversations.owner,
				CanAnswer: task.Status == "waiting" && task.Assignee == conversations.owner,
				// Respond through the assistant's own path, which rechecks the task, its revision and the user's access.
				Respond: func(ctx context.Context, method, answer string) error {
					arguments := map[string]any{"id": id, "revision": float64(revision)}
					if method == "answer" {
						arguments["answer"] = answer
					}
					scoped := *conversations
					scoped.ctx = ctx
					_, err := scoped.handle(method, arguments)

					return err
				},
			}
			if change := task.Confirmation; change != nil {
				label, err := tasks.label(change.Action)
				if err != nil {
					return err
				}
				title, heading := "filament-panels::agent.task.inbox.confirmation", "filament-panels::agent.task.confirm_action"
				if task.Status == "review" {
					title, heading = "filament-panels::agent.task.inbox.review", "filament-panels::agent.task.review_action"
				}
				item.Title = localization.Get(c, title, "action", label, "target", change.Target)
				if !item.CanAnswer && thread.Owner == conversations.owner {
					item.Heading = localization.Get(c, heading, "action", label, "target", change.Target)
					_, available := tasks.actions[change.Action]
					switch {
					case task.Status == "review":
						item.Methods = []string{"resume"}
					case available:
						item.Methods = []string{"confirm", "decline"}
					default:
						item.Methods = []string{"decline"}
					}
					switch {
					case decision != "":
						item.Description = localization.Get(c, "filament-actions::approval.status."+cmp.Or(map[string]string{"changesRequested": "changes_requested"}[decision], decision))
					case !available:
						item.Description = localization.Get(c, "filament-panels::agent.task.unavailable")
					}
					input, err := tasks.confirmationInput(change)
					if err != nil {
						return err
					}
					for index, field := range input {
						item.Input = append(item.Input, inbox.Entry{Name: "input" + strconv.Itoa(index), Label: field["label"], Value: field["value"]})
					}
				}
			} else {
				item.Title = task.Questions[len(task.Questions)-1].Question
			}
			add(item)
		}
	}

	return nil
}

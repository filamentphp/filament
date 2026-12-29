use std::collections::{BTreeMap, BTreeSet};
use std::sync::Arc;

use laravel::OrAbort;
use laravel::crypt::Encrypter;
use laravel::db;
use laravel::model::Model;
use laravel::str::Uuid;
use laravel_core::crypt::hmac;
use serde_json::Value;

use super::{ApprovalTimeline, Arguments, decision, explanation};
use crate::Context;
use crate::actions::Action;
use crate::actions::approval::{
    Required, Review, Row, Snapshot, allowed, approved, participant_id, settled,
};
use crate::history;
use crate::resources::Resource;
use crate::schemas::TimelinePage;

pub(crate) struct RecoveryFields {
    pub current: Arguments,
    pub retained: BTreeSet<String>,
    pub writable: bool,
}

impl RecoveryFields {
    fn merged(&self, input: &Arguments) -> Arguments {
        let mut data = self.current.clone();
        data.extend(input.clone());
        data
    }

    pub(super) async fn can_request<M: Model, A: Sync>(
        &self,
        review: &Review<'_, A, M>,
        user: &A,
        record: &M,
        input: &Arguments,
        reviewer_applies: bool,
    ) -> laravel::Result<bool> {
        let key = M::META.key.get(record).to_string();
        let data = if reviewer_applies {
            input
        } else {
            &self.merged(input)
        };
        allowed(
            review
                .authorize_request(user, Some(record), Some(&key), data)
                .await,
            &[401, 403, 404],
        )
    }
}

pub(crate) struct RecoveryApprovals<'a, M: Model, A> {
    timeline: ApprovalTimeline<'a, M, A>,
    action: &'a Arc<Action>,
    required: Arc<Required<A, M>>,
}

impl<'a, M: Model, A: Sync + 'static> RecoveryApprovals<'a, M, A> {
    pub fn new(
        context: &'a Context,
        resource: &'a Resource<M, A>,
        action: &'a Arc<Action>,
        user: &'a A,
        record: &'a M,
        fields: &'a RecoveryFields,
    ) -> laravel::Result<Option<Self>> {
        let Some(required) = action.approval()? else {
            return Ok(None);
        };
        if crate::models::connection(record)?.name() != db::default_connection()?.name() {
            return Ok(None);
        }
        Ok(Some(Self {
            timeline: ApprovalTimeline {
                context,
                user,
                record,
                resource,
                recovery: Some(fields),
            },
            action,
            required,
        }))
    }

    pub async fn page(
        &self,
        cursor: Option<&str>,
        focus: Option<&str>,
    ) -> laravel::Result<TimelinePage> {
        self.timeline
            .page(
                [(self.action, Arc::clone(&self.required))],
                &history::subject(self.timeline.record)?,
                cursor,
                focus,
            )
            .await
    }

    pub async fn can_request(&self, changes: &Arguments) -> laravel::Result<bool> {
        self.timeline
            .recovery
            .or_abort(404)?
            .can_request(
                &self.timeline.review(&self.required),
                self.timeline.user,
                self.timeline.record,
                changes,
                self.required.reviewer_applies(),
            )
            .await
    }

    pub async fn request(
        &self,
        entry: &str,
        input: Arguments,
        data: &Arguments,
        identifier: Option<String>,
    ) -> laravel::Result<()> {
        let review = self.timeline.review(&self.required);
        let (user, record) = (self.timeline.user, self.timeline.record);
        let fields = self.timeline.recovery.or_abort(404)?;
        let mut snapshot = Snapshot::single(M::META.key.get(record).to_string(), input, identifier);
        let authorized = if self.required.reviewer_applies() {
            &snapshot.input
        } else {
            data
        };
        review
            .authorize_request(user, Some(record), snapshot.target(), authorized)
            .await?;
        snapshot.recovery_of = Some(entry.to_owned());
        snapshot.original = Some(
            snapshot
                .input
                .keys()
                .map(|name| (name.clone(), fields.current[name].clone()))
                .collect(),
        );
        if !self.required.reviewer_applies() {
            snapshot.fingerprint = Some(fingerprint(entry, data)?);
        }
        let rounds = review.rounds()?;
        let requester = review.participant(user)?;
        let target = history::subject(record)?;
        let previous = rounds.open_for(&requester, &target).await?;
        rounds
            .request(&requester, &snapshot, Some(&target), previous.as_deref())
            .await?;
        Ok(())
    }

    async fn row(&self, id: &str, lock: bool) -> laravel::Result<Row> {
        if id.parse::<Uuid>().is_err() {
            return Err(laravel::abort(422));
        }
        let review = self.timeline.review(&self.required);
        let row = review.rounds()?.row(id, lock).await?.or_abort(404)?;
        if row.target != Some(history::subject(self.timeline.record)?)
            || !self.timeline.is_visible(&review, &row).await?
        {
            return Err(laravel::abort(404));
        }
        if row.superseded_at.is_some() || row.outcome.is_some() {
            return Err(laravel::abort(409));
        }
        Ok(row)
    }

    pub async fn decide(&self, arguments: &Arguments) -> laravel::Result<()> {
        let id = arguments.get("id").and_then(Value::as_str).or_abort(422)?;
        self.row(id, true).await?;
        self.timeline
            .review(&self.required)
            .decide(
                self.timeline.user,
                id,
                decision(arguments)?,
                explanation(arguments.get("explanation"))?.as_deref(),
                Some(self.timeline.record.clone()),
            )
            .await
    }

    pub async fn check(
        &self,
        id: &str,
        entry: &str,
        identifier: Option<&str>,
        lock: bool,
    ) -> laravel::Result<RecoveryRound> {
        let row = self.row(id, lock).await?;
        let snapshot: Snapshot = serde_json::from_str(&row.snapshot)?;
        if snapshot.recovery_of.as_deref() != Some(entry) {
            return Err(laravel::abort(404));
        }
        let review = self.timeline.review(&self.required);
        let (user, record) = (self.timeline.user, self.timeline.record);
        let participant = review.participant(user)?;
        let requester = if self.required.reviewer_applies() {
            if row.requester == participant || row.decision.is_some() {
                return Err(laravel::abort(403));
            }
            review
                .authorize_decision(
                    user,
                    &snapshot,
                    &[(snapshot.target().map(str::to_owned), Some(record.clone()))],
                )
                .await?;
            Some(participant_id(&row.requester)?)
        } else {
            review
                .rounds()?
                .check(&participant, id, Some(&snapshot), lock)
                .await?;
            let data = self
                .timeline
                .recovery
                .or_abort(404)?
                .merged(&snapshot.input);
            if identifier != snapshot.read_identifier.as_deref()
                || snapshot.fingerprint != Some(fingerprint(entry, &data)?)
            {
                return Err(laravel::abort(409));
            }
            review
                .authorize_request(user, Some(record), snapshot.target(), &data)
                .await?;
            None
        };
        Ok(RecoveryRound {
            id: row.id,
            requester,
            snapshot,
        })
    }

    pub async fn run(
        &self,
        round: &RecoveryRound,
        data: &Arguments,
        reason: Option<&Value>,
        write: impl Future<Output = laravel::Result<()>>,
    ) -> laravel::Result<laravel::Result<()>> {
        let review = self.timeline.review(&self.required);
        let rounds = review.rounds()?;
        let (user, record) = (self.timeline.user, self.timeline.record);
        let participant = review.participant(user)?;
        let id = &round.id;
        let snapshot = &round.snapshot;
        if self.required.reviewer_applies() {
            let mut final_input = snapshot.clone();
            final_input.input.clone_from(data);
            review
                .authorize_decision(
                    user,
                    &final_input,
                    &[(snapshot.target().map(str::to_owned), Some(record.clone()))],
                )
                .await?;
            final_input
                .input
                .retain(|name, _| snapshot.input.contains_key(name));
            rounds
                .decide(
                    &participant,
                    id,
                    "approved",
                    explanation(reason)?.as_deref(),
                    Some(&final_input.input),
                )
                .await?;
        } else {
            if snapshot.fingerprint
                != Some(fingerprint(
                    snapshot.recovery_of.as_deref().or_abort(409)?,
                    data,
                )?)
            {
                return Err(laravel::abort(409));
            }
            review
                .authorize_request(user, Some(record), snapshot.target(), data)
                .await?;
            rounds.reserve(&participant, id).await?;
        }
        // The edit and its verified reversal share a savepoint. Keep a failed attempt's outcome.
        let result = db::transaction(async |_| approved(self.action, write).await).await;
        if let Some(outcome) = match &result {
            Ok(()) => Some("success"),
            Err(error) => settled(error),
        } {
            rounds.finish(id, Some(outcome)).await?;
        }
        Ok(result)
    }
}

pub(crate) struct RecoveryRound {
    pub id: String,
    pub requester: Option<String>,
    snapshot: Snapshot,
}

impl RecoveryRound {
    pub fn input(&self) -> &Arguments {
        &self.snapshot.input
    }

    pub fn original(&self, name: &str) -> laravel::Result<&Value> {
        self.snapshot
            .original
            .as_ref()
            .and_then(|values| values.get(name))
            .or_abort(409)
    }
}

// Bind even unretained inputs to the approval without storing them or a guessable checksum.
fn fingerprint(entry: &str, input: &Arguments) -> laravel::Result<String> {
    let sorted: BTreeMap<_, _> = input.iter().collect();
    let binding = serde_json::to_vec(&("recovery.input", entry, sorted))?;
    let encrypter = Encrypter::from_config(&laravel::config().app)?;
    Ok(hmac::sign(encrypter.key(), [binding]))
}

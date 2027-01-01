use std::collections::BTreeMap;
use std::sync::Arc;

use laravel::validation::InvalidInput;
use serde::Deserialize;
use serde_json::{Map, Value, json};

use super::Modal;
use super::{
    Component, CustomComponent, Inner, Layout, Method, MethodMode, MethodResponse, Schema,
};
use crate::actions::ParentForm;
use crate::expression::Operand;
use crate::panel::MethodRequest;
use crate::props::Prop;
use crate::tree::{self, Mode, Tree};
use crate::{Context, Page};

impl From<BTreeMap<String, Modal>> for Prop<BTreeMap<String, Modal>> {
    fn from(modals: BTreeMap<String, Modal>) -> Self {
        Self::fixed(modals)
    }
}

impl<K: Into<String>, const N: usize> From<[(K, Modal); N]> for Prop<BTreeMap<String, Modal>> {
    fn from(modals: [(K, Modal); N]) -> Self {
        Self::fixed(
            modals
                .into_iter()
                .map(|(name, modal)| (name.into(), modal))
                .collect(),
        )
    }
}

#[derive(Clone, Debug, Default)]
pub(crate) struct Surfaces(
    Arc<BTreeMap<String, Modal>>,
    Option<Prop<BTreeMap<String, Modal>>>,
);

impl Surfaces {
    pub(crate) fn defaults(&mut self, defaults: Prop<BTreeMap<String, Modal>>) {
        self.1 = Some(defaults);
    }

    // Merge only the final declaration, before startup validation walks fixed schemas.
    pub(crate) fn apply_fixed_defaults(&mut self) {
        if let Some(defaults) = self.1.as_ref().and_then(Prop::value) {
            let surfaces = Arc::make_mut(&mut self.0);
            for (name, modal) in defaults {
                surfaces
                    .entry(name.clone())
                    .or_insert_with(|| modal.clone());
            }
            self.1 = None;
        }
    }

    async fn resolved(&self, context: &Context) -> laravel::Result<Arc<BTreeMap<String, Modal>>> {
        let mut surfaces = if let Some(defaults) = &self.1 {
            let mut surfaces = defaults.resolve(context).await?;
            surfaces.extend(
                self.0
                    .iter()
                    .map(|(name, modal)| (name.clone(), modal.clone())),
            );
            for (name, modal) in &surfaces {
                validate_surface(name, modal)?;
            }
            Arc::new(surfaces)
        } else {
            Arc::clone(&self.0)
        };
        if context.entry_scope.read_only_table
            && surfaces
                .values()
                .any(|modal| modal.surface.requires_editor())
        {
            Arc::make_mut(&mut surfaces).retain(|_, modal| !modal.surface.requires_editor());
        }
        Ok(surfaces)
    }

    pub(crate) fn set(&mut self, name: String, modal: Option<Modal>) {
        let surfaces = Arc::make_mut(&mut self.0);
        if let Some(modal) = modal {
            surfaces.insert(name, modal);
        } else {
            surfaces.remove(&name);
        }
    }

    pub(crate) fn has_modal(&self) -> bool {
        self.contains("modal")
    }

    pub(crate) fn opens_editor(&self) -> bool {
        self.0
            .get("modal")
            .is_some_and(|modal| modal.surface.requires_editor())
    }

    #[cfg(feature = "database")]
    pub(crate) fn configured_modal(&self) -> Option<&Modal> {
        self.0.get("modal")
    }

    pub(crate) fn contains(&self, name: &str) -> bool {
        self.0.contains_key(name)
    }

    pub(crate) fn take_modal(&mut self) -> Option<Modal> {
        Arc::make_mut(&mut self.0).remove("modal")
    }

    pub(crate) fn modal(&mut self) -> &mut Modal {
        Arc::make_mut(&mut self.0)
            .entry("modal".to_owned())
            .or_default()
    }

    pub(crate) fn is_empty(&self) -> bool {
        self.0.is_empty() && self.1.is_none()
    }

    #[cfg(feature = "database")]
    pub(crate) fn modals(&self) -> impl Iterator<Item = &Modal> {
        self.0.values()
    }

    pub(crate) async fn validate(
        &self,
        key: Option<&str>,
        methods: &BTreeMap<String, Method>,
        mode: Mode<'_>,
    ) -> laravel::Result<()> {
        if self.is_empty() {
            return Ok(());
        }
        if key.is_none_or(str::is_empty) {
            return Err(laravel::Error::msg("a surface owner needs a key"));
        }
        if methods.keys().any(|name| self.method(name).is_some()) {
            return Err(laravel::Error::msg(
                "a surface owner cannot override surface transport methods",
            ));
        }
        for (name, modal) in self.0.iter() {
            validate_surface(name, modal)?;
            if let Mode::Static(_) = mode {
                let tree = Box::pin(modal.surface.tree(
                    modal.surface.schema.value().cloned().unwrap_or_default(),
                    modal.footer_schema(),
                    mode,
                ))
                .await?;
                let problems = Box::pin(Page::tree_problems(&tree, None)).await?;
                if !problems.is_empty() {
                    return Err(laravel::Error::msg(format!(
                        "surface `{name}`{}",
                        problems.join(", ")
                    )));
                }
            }
        }
        Ok(())
    }

    pub(crate) async fn render(&self, context: &Context) -> laravel::Result<Map<String, Value>> {
        let mut definitions = Map::new();
        for (name, modal) in self.resolved(context).await?.iter() {
            definitions.insert(name.clone(), modal.definition(name, context).await?);
        }
        Ok(definitions)
    }

    pub(crate) fn method(&self, name: &str) -> Option<Method> {
        if self.is_empty() {
            return None;
        }
        let mode = match name {
            "prepareSurface" | "readSurface" => MethodMode::Read,
            "surface" => MethodMode::Isolated,
            "applySurface" => MethodMode::Apply,
            _ => return None,
        };
        let prepare = name == "prepareSurface";
        let surfaces = self.clone();
        Some(Method {
            mode,
            settle_pending: false,
            validate_parent: mode == MethodMode::Apply
                && surfaces.0.values().any(|modal| {
                    modal
                        .surface
                        .apply
                        .as_ref()
                        .is_some_and(|(_, method)| method.validate_parent)
                }),
            function: Arc::new(move |context, mut arguments| {
                let surfaces = surfaces.clone();
                Box::pin(async move {
                    let resolved = surfaces.resolved(&context).await?;
                    let name = arguments
                        .remove("surface")
                        .ok_or_else(|| laravel::abort(404))?;
                    let name = name.as_str().ok_or_else(|| laravel::abort(404))?;
                    let modal = resolved.get(name).ok_or_else(|| laravel::abort(404))?;
                    let surface = &modal.surface;
                    let key = arguments.remove("key");
                    if !prepare
                        && key
                            .as_ref()
                            .and_then(Value::as_str)
                            .is_none_or(str::is_empty)
                    {
                        return Err(invalid_arguments());
                    }
                    if key.is_some_and(|key| key != surface.key.as_deref().unwrap_or(name)) {
                        return Err(laravel::abort(404));
                    }
                    let mut mount = match arguments.remove("mount") {
                        None => Map::new(),
                        Some(Value::Object(mount)) => mount,
                        _ => return Err(invalid_arguments()),
                    };
                    if surface.submit_another
                        && arguments
                            .get("request")
                            .is_some_and(|request| request["arguments"]["another"] == true)
                    {
                        mount.insert("another".to_owned(), true.into());
                    }
                    let owner = context.with_arguments(mount);
                    if prepare {
                        let mut content =
                            surface.prepare(&owner, name, modal.footer_schema()).await?;
                        for (key, setting) in [
                            ("heading", &modal.heading),
                            ("submitActionLabel", &modal.submit_action_label),
                        ] {
                            if let Some(setting) = setting
                                && !setting.is_local()
                            {
                                content[key] = setting.resolve(&owner).await?.into();
                            }
                        }
                        return Ok(content.into());
                    }
                    let request = arguments
                        .remove("request")
                        .filter(Value::is_object)
                        .ok_or_else(invalid_arguments)?;
                    let request: NestedRequest =
                        serde_json::from_value(request).map_err(|_| invalid_arguments())?;
                    let mut request = MethodRequest::from(request);
                    request.require()?;
                    let owner = submitting(owner, mode, &request);
                    let mut mounted = owner.mounted(name);
                    // Resolving an action schema turns argument-dependent defaults into literals.
                    mounted.from_dynamic_schema |=
                        !surfaces.contains(name) || surface.schema.value().is_none();
                    mounted.record_action = request.take_record_action()?;
                    let (tree, _) = surface
                        .resolve(&owner, &mut mounted, modal.footer_schema())
                        .await?;
                    let dispatch = Dispatch::Mounted {
                        mode,
                        owner: &owner,
                        surface,
                    };
                    Page::dispatch(&tree, &mounted, request, dispatch)
                        .await?
                        .map(Into::into)
                        .ok_or_else(|| laravel::abort(404))
                })
            }),
        })
    }
}

/// The caller with the state paths an applied request sent, so a forged value for a hidden pivot
/// field is still refused after the form drops it.
#[cfg_attr(
    not(feature = "database"),
    expect(
        unused_mut,
        unused_variables,
        reason = "only pivot fields read the sent paths"
    )
)]
fn submitting(mut owner: Context, mode: MethodMode, request: &MethodRequest) -> Context {
    #[cfg(feature = "database")]
    if mode == MethodMode::Apply {
        owner.submitted_fields = request
            .state
            .as_ref()
            .map(|state| Arc::new(state.keys().cloned().collect()));
    }
    owner
}

fn validate_surface(name: &str, modal: &Modal) -> laravel::Result<()> {
    if !name.as_bytes().first().is_some_and(u8::is_ascii_alphabetic)
        || !name
            .bytes()
            .all(|character| character.is_ascii_alphanumeric() || matches!(character, b'-' | b'_'))
    {
        return Err(laravel::Error::msg("invalid surface name"));
    }
    if modal.surface.key.as_deref() == Some("") {
        return Err(laravel::Error::msg("a surface key cannot be empty"));
    }
    modal.validate_footer()
}

#[derive(Clone, Debug)]
pub(crate) struct Surface {
    pub(crate) schema: Prop<Schema>,
    pub(crate) footer: Option<Schema>,
    pub(crate) key: Option<String>,
    pub(crate) lazy: Option<bool>,
    pub(crate) close: bool,
    pub(crate) discard: Option<bool>,
    pub(crate) submit_another: bool,
    pub(crate) apply: Option<(String, Method)>,
    pub(crate) fill: BTreeMap<String, BTreeMap<String, Operand>>,
}

impl Surface {
    /// The content and footer components, or `None` when a callback builds the content.
    #[cfg(feature = "database")]
    pub(crate) fn fixed_components(&self) -> Option<Vec<Component>> {
        let content = self.schema.value()?;
        Some(
            content
                .components
                .iter()
                .chain(
                    self.footer
                        .iter()
                        .flat_map(|footer| footer.components.iter()),
                )
                .cloned()
                .collect(),
        )
    }

    pub(crate) fn has_body(&self) -> bool {
        self.schema
            .value()
            .is_none_or(|schema| !schema.components.is_empty())
    }

    fn requires_editor(&self) -> bool {
        self.apply.is_some() || !self.fill.is_empty()
    }

    pub(crate) fn footer_target<'a>(&'a self, node: &'a CustomComponent) -> Option<&'a String> {
        match node.parent_form() {
            Some(ParentForm::Inherit(true)) => self.apply.as_ref().map(|(key, _)| key),
            Some(ParentForm::Named(key)) => Some(key),
            _ => None,
        }
    }

    fn validate_tree(&self, tree: &Tree) -> laravel::Result<()> {
        let footer = tree.index_of("footer");
        for (index, entry) in tree.entries.iter().enumerate() {
            if entry.form().is_some_and(|form| form.submits_directly) {
                return Err(laravel::Error::msg(
                    "submit_directly() is only supported on page forms, not in mounted surfaces",
                ));
            }
            let Some(Inner::Node(node)) = entry.component.as_ref().map(|component| &*component.0)
            else {
                continue;
            };
            if !node.methods.values().any(|method| method.validate_parent) {
                continue;
            }
            // Fixed declarations are checked before projection, so a bound footer root
            // also supplies a form for every action in its group.
            let owned = tree.with_ancestors(index).into_iter().any(|index| {
                let ancestor = &tree.entries[index];
                ancestor.form().is_some()
                    || ancestor.parent == footer
                        && matches!(ancestor.component.as_ref().map(|component| &*component.0),
                        Some(Inner::Node(root)) if self.footer_target(root).is_some())
            });
            if !owned {
                return Err(laravel::Error::msg(
                    "validate_parent_form() requires a surrounding form",
                ));
            }
        }
        Ok(())
    }

    async fn tree(
        &self,
        mut schema: Schema,
        mut actions: Schema,
        mode: Mode<'_>,
    ) -> laravel::Result<Tree> {
        if matches!(mode, Mode::Live { context, .. } if context.entry_scope.read_only_table) {
            // A footer proxy must not outlive the editor it addresses.
            Arc::make_mut(&mut actions.components).retain(|component| {
                !matches!(&*component.0, Inner::Node(node) if self.footer_target(node).is_some())
            });
        }
        let mut bound: BTreeMap<String, Vec<Component>> = BTreeMap::new();
        for component in Arc::make_mut(&mut actions.components) {
            let Inner::Node(node) = &*component.0 else {
                continue;
            };
            let (Some(form), Some(name)) = (self.footer_target(node), &node.key) else {
                continue;
            };
            bound
                .entry(form.clone())
                .or_default()
                .push(component.clone());
            // At startup walk the real declarations even if a callback supplies the form.
            if matches!(mode, Mode::Live { .. }) {
                let mut proxy = CustomComponent::new(
                    "footer-action",
                    json!({"form":form, "action":format!("{form}.modalFooter.{name}")}),
                )
                .key(name);
                // Only the real action has access to its form's filled state.
                if node.placement.is_local() {
                    proxy.placement.clone_from(&node.placement);
                }
                *component = proxy.into();
            }
        }
        let footer = CustomComponent::new("slot", json!({"slot":"footer"}))
            .key("footer")
            .schema(actions);
        Arc::make_mut(&mut schema.components).push(footer.into());
        let mut tree = tree::resolve(&schema, &[], &[], mode).await?;
        self.validate_tree(&tree)?;
        tree.validate_form_targets(
            match mode {
                Mode::Static(_) => None,
                Mode::Live { context, .. } => Some(context),
            },
            Some(self),
        )?;

        for (key, children) in bound {
            let index = tree.index_of(&key);
            if matches!(mode, Mode::Static(_))
                && index.is_none()
                && !key.is_empty()
                && (self.schema.value().is_none() || tree.may_be_dynamic(&key))
            {
                continue;
            }
            if tree.index_of(&format!("{key}.modalFooter")).is_some() {
                return Err(laravel::Error::msg(format!(
                    "form `{key}` reserves the modalFooter key for footer actions"
                )));
            }

            // The same declaration can be reused by other surfaces and requests.
            let Some(Inner::Form(form)) = index
                .and_then(|index| tree.entries[index].component.as_mut())
                .map(|component| Arc::make_mut(&mut component.0))
            else {
                return Err(laravel::Error::msg(format!(
                    "parent_form() must address a local form `{key}`"
                )));
            };
            let slot = CustomComponent::new("slot", json!({"slot":"modalFooter"}))
                .key("modalFooter")
                .schema(children);
            Arc::make_mut(&mut form.schema.components).push(slot.into());
        }
        Ok(tree)
    }

    async fn resolve(
        &self,
        owner: &Context,
        mounted: &mut Context,
        footer: Schema,
    ) -> laravel::Result<(Tree, Layout)> {
        mounted.entry_scope.read_only_table = owner.entry_scope.read_only_table;
        let schema = self.schema.resolve(owner).await?;
        let layout = schema.layout.clone();
        let tree = self
            .tree(
                schema,
                footer,
                Mode::Live {
                    context: mounted,
                    state: mounted.state(),
                    discover_hidden_schemas: false,
                    schemas_hidden: false,
                },
            )
            .await?;
        if tree.fields().next().is_some() {
            return Err(laravel::Error::msg(
                "surface fields must belong to an explicit form",
            ));
        }
        let form = |key: &str| {
            tree.index_of(key)
                .filter(|index| tree.entries[*index].form().is_some())
        };
        if let Some((key, _)) = &self.apply
            && form(key).is_none()
        {
            return Err(laravel::Error::msg(
                "apply_using() must address a local form",
            ));
        }
        for (key, fields) in &self.fill {
            let index = form(key)
                .ok_or_else(|| laravel::Error::msg("surface fill() must address a local form"))?;
            if tree
                .hidden_disabled(index, mounted, mounted.state())
                .await?
                .0
            {
                return Err(laravel::Error::msg(
                    "surface fill() cannot address a hidden form",
                ));
            }
            Arc::make_mut(&mut mounted.fill_paths)
                .insert(key.clone(), fields.keys().cloned().collect());
        }
        Ok((tree, layout))
    }

    pub(crate) async fn prepare(
        &self,
        owner: &Context,
        name: &str,
        footer: Schema,
    ) -> laravel::Result<Value> {
        let mut mounted = owner.mounted(name);
        let (tree, layout) = self.resolve(owner, &mut mounted, footer).await?;
        for key in self.fill.keys() {
            let index = tree.index_of(key).expect("validated local form");
            tree.reveal_lazy_ancestors(index, &mut mounted);
        }
        let schema = tree
            .render_all(&tree.roots, &mounted, mounted.state())
            .await?;
        let mut content = json!({"schema":schema});
        let layout = layout.resolve(&mounted).await?;
        if !layout.is_default() {
            content["schemaLayout"] = json!(layout);
        }
        if !self.fill.is_empty() {
            let mut fill = Map::new();
            for (key, fields) in &self.fill {
                let bindings = fields
                    .iter()
                    .map(|(path, value)| {
                        (
                            path.clone(),
                            value.0.absolute(owner.container_levels()).to_json(),
                        )
                    })
                    .collect();
                fill.insert(key.clone(), Value::Object(bindings));
            }
            content["fill"] = Value::Object(fill);
        }
        Ok(content)
    }
}

impl Default for Surface {
    fn default() -> Self {
        Self {
            schema: Prop::fixed(Schema::default()),
            footer: None,
            key: None,
            lazy: None,
            close: true,
            discard: None,
            submit_another: false,
            apply: None,
            fill: BTreeMap::new(),
        }
    }
}

#[derive(Clone, Copy)]
pub(crate) enum Dispatch<'a> {
    Page,
    Embedded,
    Mounted {
        mode: MethodMode,
        owner: &'a Context,
        surface: &'a Surface,
    },
}

impl Dispatch<'_> {
    pub(crate) fn check(self, mode: MethodMode) -> laravel::Result<()> {
        let read_only = match self {
            Self::Page => false,
            Self::Embedded => true,
            Self::Mounted { mode, owner, .. } => {
                mode == MethodMode::Read || owner.entry_scope.read_only_table
            }
        };
        if read_only && mode != MethodMode::Read {
            return Err(laravel::abort(403));
        }
        Ok(())
    }

    pub(crate) fn target(self, submit: Option<&str>) -> laravel::Result<()> {
        if let Self::Mounted { mode, surface, .. } = self {
            let applying = surface
                .apply
                .as_ref()
                .is_some_and(|(key, _)| Some(key.as_str()) == submit);
            if applying != (mode == MethodMode::Apply) {
                return Err(laravel::abort(403));
            }
        }
        Ok(())
    }

    pub(crate) fn close(self) -> Option<bool> {
        match self {
            Self::Page | Self::Embedded => None,
            Self::Mounted { surface, .. } => {
                Some(surface.close && (surface.apply.is_none() || self.applies()))
            }
        }
    }

    pub(crate) fn applies(self) -> bool {
        matches!(
            self,
            Self::Mounted {
                mode: MethodMode::Apply,
                ..
            }
        )
    }

    pub(crate) async fn handoff(
        self,
        values: Map<String, Value>,
        result: Value,
    ) -> laravel::Result<MethodResponse> {
        match self {
            Self::Mounted {
                mode: MethodMode::Apply,
                owner,
                surface,
            } => {
                let (_, apply) = surface.apply.as_ref().ok_or_else(|| laravel::abort(403))?;
                apply.call(owner.with_result(result), values).await
            }
            Self::Page | Self::Embedded => Ok(Value::Null.into()),
            Self::Mounted { .. } => Ok(result.into()),
        }
    }
}

#[derive(Deserialize)]
struct NestedRequest {
    component: String,
    form: Option<String>,
    table: Option<Map<String, Value>>,
    method: String,
    arguments: Map<String, Value>,
    state: Map<String, Value>,
    #[serde(rename = "loadedSchemas")]
    loaded_schemas: Option<Vec<String>>,
    #[serde(rename = "editBaseline")]
    edit_baseline: Option<Value>,
    resolutions: Option<Value>,
    #[serde(default)]
    updated: Vec<String>,
    #[serde(default)]
    old: Map<String, Value>,
}

impl From<NestedRequest> for MethodRequest {
    fn from(request: NestedRequest) -> Self {
        Self {
            component: request.component,
            form: request.form,
            table: request.table,
            method: request.method,
            arguments: Some(request.arguments),
            state: Some(request.state),
            loaded_schemas: request.loaded_schemas,
            edit_baseline: request.edit_baseline,
            resolutions: request.resolutions,
            updated: Some(request.updated),
            old: Some(request.old),
        }
    }
}

fn invalid_arguments() -> laravel::Error {
    InvalidInput::new()
        .with(
            "arguments",
            crate::localization::get("filament-forms::validation.items.invalid_arguments"),
        )
        .into()
}

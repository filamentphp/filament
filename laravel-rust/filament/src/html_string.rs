use html5gum::{Token, Tokenizer, naive_next_state};
use laravel::str::Str;
use serde::Serialize;

use crate::props::Prop;

/// HTML for the browser to sanitize, with its plain text for copying and labels.
#[derive(Clone, Debug, Eq, PartialEq, Serialize)]
pub struct HtmlString {
    html: String,
    plain: String,
}

impl HtmlString {
    /// Marks the content as HTML. Escape interpolated values before including them.
    #[must_use]
    pub fn new(html: impl Into<String>) -> Self {
        let html = html.into();
        let plain = plain_text(&html);
        Self { html, plain }
    }

    /// The original markup, before browser sanitization.
    #[must_use]
    pub fn as_str(&self) -> &str {
        &self.html
    }

    /// The text without tags or non-content elements, with entities decoded and whitespace collapsed.
    #[must_use]
    pub fn plain(&self) -> &str {
        &self.plain
    }
}

impl From<HtmlString> for Prop<HtmlString> {
    fn from(html: HtmlString) -> Self {
        Self::fixed(html)
    }
}

impl From<HtmlString> for Prop<Option<HtmlString>> {
    fn from(html: HtmlString) -> Self {
        Self::fixed(Some(html))
    }
}

fn plain_text(html: &str) -> String {
    let mut tokenizer = Tokenizer::new(html);
    let mut text = String::new();
    let mut skipped = 0_usize;

    while let Some(Ok(token)) = tokenizer.next() {
        let (name, opening) = match token {
            Token::String(value) if skipped == 0 => {
                text.push_str(&String::from_utf8_lossy(&value));
                continue;
            }
            Token::StartTag(tag) => {
                if tag.self_closing
                    && (skipped > 0 || matches!(tag.name.as_slice(), b"svg" | b"math"))
                {
                    continue;
                }
                // Treat script and style bodies as raw text, even when they contain apparent tags.
                if let Some(state) = naive_next_state(&tag.name) {
                    tokenizer.set_state(state);
                }
                (tag.name, true)
            }
            Token::EndTag(tag) => (tag.name, false),
            _ => continue,
        };

        match name.as_slice() {
            b"script" | b"style" | b"template" | b"noscript" | b"svg" | b"math" => {
                if opening {
                    skipped += 1;
                } else {
                    skipped = skipped.saturating_sub(1);
                }
            }
            _ if skipped > 0 => {}
            // A list's last item and a table's last cell can omit their end tags.
            b"br" | b"hr" | b"p" | b"div" | b"ul" | b"ol" | b"li" | b"blockquote" | b"pre"
            | b"h1" | b"h2" | b"h3" | b"h4" | b"h5" | b"h6" | b"table" | b"td" | b"th" => {
                text.push(' ');
            }
            _ => {}
        }
    }

    text.squish()
}

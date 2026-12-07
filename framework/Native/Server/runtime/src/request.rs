use std::rc::Rc;

use percent_encoding::percent_decode;

use crate::value::{fallback, numeric_str, Arr, Key, Num, V, R};

const NEVER_TRIMMED: [&[u8]; 3] = [b"current_password", b"password", b"password_confirmation"];

/// TrimStrings followed by ConvertEmptyStringsToNull. Strings whose trimming needs PCRE's
/// Unicode whitespace rules are left to PHP.
fn clean(value: V, top_key: Option<&Key>) -> R<V> {
    match value {
        V::Str(s) => {
            let skip = matches!(top_key, Some(Key::S(k)) if NEVER_TRIMMED.contains(&&k[..]));
            let edge = |c: Option<&u8>| c.is_some_and(|c| c.is_ascii_whitespace() || *c == 0x0b || *c >= 0x80);
            if !skip && (edge(s.first()) || edge(s.last())) {
                return fallback("input that TrimStrings would change");
            }
            Ok(if s.is_empty() { V::Null } else { V::Str(s) })
        }
        V::Arr(a) => {
            let mut out = Arr::with_capacity(a.len());
            for (k, v) in a.iter() {
                out.insert(k.clone(), clean(v.clone(), None)?);
            }
            Ok(V::arr(out))
        }
        other => Ok(other),
    }
}

fn clean_all(arr: Arr) -> R<Arr> {
    let mut out = Arr::with_capacity(arr.len());
    for (k, v) in arr.entries() {
        let cleaned = clean(v, Some(&k))?;
        out.insert(k, cleaned);
    }
    Ok(out)
}

/// `$request->query()` for flat query strings; PHP's bracket, dot and space key rules fall back.
pub fn query(query: Option<&str>) -> R<Arr> {
    let mut out = Arr::new();
    let Some(query) = query else {
        return Ok(out);
    };
    for pair in query.split('&').filter(|p| !p.is_empty()) {
        let (name, value) = pair.split_once('=').unwrap_or((pair, ""));
        let name = form_decode(name);
        if name.is_empty() || name.iter().any(|c| matches!(c, b'[' | b']' | b'.' | b' ' | 0)) {
            return fallback("query string keys PHP rewrites");
        }
        let key = Key::from_bytes(&name);
        if out.get(&key).is_some() {
            return fallback("repeated query string keys");
        }
        out.insert(key, V::Str(Rc::from(form_decode(value))));
    }
    clean_all(out)
}

fn form_decode(text: &str) -> Vec<u8> {
    let plus = text.replace('+', " ");
    percent_decode(plus.as_bytes()).collect()
}

/// The decoded JSON body when the request is JSON and the body is an object.
pub fn json_body(content_type: Option<&str>, body: &[u8]) -> R<Option<Arr>> {
    let is_json = content_type.is_some_and(|t| t.contains("/json") || t.contains("+json"));
    if !is_json {
        return if body.is_empty() { Ok(None) } else { fallback("request bodies other than JSON") };
    }
    let parsed: serde_json::Value = match serde_json::from_slice(body) {
        Ok(v) => v,
        Err(_) => return fallback("a body that is not valid JSON"),
    };
    match from_json(&parsed, 0)? {
        V::Arr(a) => Ok(Some(clean_all(Rc::try_unwrap(a).unwrap_or_else(|a| (*a).clone()))?)),
        V::Null if body.iter().all(|c| c.is_ascii_whitespace()) => Ok(None),
        _ => fallback("a JSON body that is not an object"),
    }
}

fn from_json(value: &serde_json::Value, depth: usize) -> R<V> {
    if depth > 512 {
        return fallback("JSON nested too deeply");
    }
    Ok(match value {
        serde_json::Value::Null => V::Null,
        serde_json::Value::Bool(b) => V::Bool(*b),
        serde_json::Value::Number(n) => match (n.as_i64(), n.as_f64()) {
            (Some(i), _) => V::Int(i),
            (None, Some(f)) => V::Float(f),
            _ => return fallback("a JSON number PHP reads differently"),
        },
        serde_json::Value::String(s) => V::str(s),
        serde_json::Value::Array(items) => {
            let mut arr = Arr::with_capacity(items.len());
            for item in items {
                arr.push(from_json(item, depth + 1)?)?;
            }
            V::arr(arr)
        }
        serde_json::Value::Object(map) => {
            let mut arr = Arr::with_capacity(map.len());
            for (k, v) in map {
                arr.insert(Key::str(k), from_json(v, depth + 1)?);
            }
            V::arr(arr)
        }
    })
}

/// `$request->all()`: the JSON body over the query string.
pub fn all(json: Option<&Arr>, query: &Arr) -> V {
    let mut out = json.cloned().unwrap_or_default();
    for (k, v) in query.iter() {
        if out.get(&k).is_none() {
            out.insert(k.clone(), v.clone());
        }
    }
    V::arr(out)
}

/// A closure parameter typed `int` receiving a route segment, in PHP's coercive mode.
pub fn route_int(segment: &str) -> R<V> {
    let digits = segment.strip_prefix('-').unwrap_or(segment);
    let canonical = !digits.is_empty() && digits.bytes().all(|c| c.is_ascii_digit()) && (digits == "0" || !digits.starts_with('0'));
    match segment.parse::<i64>() {
        Ok(i) if canonical => Ok(V::Int(i)),
        _ => fallback("a route parameter PHP converts with a warning or an error"),
    }
}

pub fn route_str(segment: &str) -> V {
    V::str(segment)
}

#[derive(Clone, Copy, Debug)]
pub enum Rule {
    Required,
    Nullable,
    Sometimes,
    Bail,
    String,
    Integer,
    Numeric,
    Boolean,
    Array,
    Max(f64),
    Min(f64),
}

/// `$request->validate()` with Laravel's rule order: a rule is skipped for missing or blank
/// values unless it is implicit, for null when the field is nullable, and a field stops at its
/// first failure under `bail` or after a failed implicit rule. Failures are (field, rule) indexes.
pub fn validate(data: &V, rules: &[(&str, &[Rule])]) -> R<std::result::Result<V, Vec<(usize, usize)>>> {
    let data = data.as_arr()?;
    let mut validated = Arr::with_capacity(rules.len());
    let mut failures = Vec::new();
    for (field_index, (field, field_rules)) in rules.iter().enumerate() {
        let key = Key::str(field);
        let value = data.get(&key);
        if value.is_none() && field_rules.iter().any(|r| matches!(r, Rule::Sometimes)) {
            continue;
        }
        let numeric_rules = field_rules.iter().any(|r| matches!(r, Rule::Integer | Rule::Numeric));
        let nullable = field_rules.iter().any(|r| matches!(r, Rule::Nullable));
        let bail = field_rules.iter().any(|r| matches!(r, Rule::Bail));
        let mut failed = false;
        for (rule_index, rule) in field_rules.iter().enumerate() {
            if matches!(rule, Rule::Nullable | Rule::Sometimes | Rule::Bail) {
                continue;
            }
            if failed && bail {
                break;
            }
            let implicit = matches!(rule, Rule::Required);
            let validatable = match value {
                None => implicit,
                Some(V::Str(s)) if blank(s) => implicit,
                Some(V::Null) => implicit || !nullable,
                Some(_) => true,
            };
            if !validatable {
                continue;
            }
            if !passes(*rule, value.unwrap_or(&V::Null), numeric_rules)? {
                failures.push((field_index, rule_index));
                failed = true;
                if implicit {
                    break;
                }
            }
        }
        if let (false, Some(value)) = (failed, value) {
            validated.insert(key, value.clone());
        }
    }
    Ok(if failures.is_empty() { Ok(V::arr(validated)) } else { Err(failures) })
}

fn blank(s: &[u8]) -> bool {
    s.iter().all(|c| matches!(c, 32 | 9 | 10 | 13 | 0 | 11))
}

fn passes(rule: Rule, value: &V, numeric_rules: bool) -> R<bool> {
    Ok(match rule {
        Rule::Nullable | Rule::Sometimes | Rule::Bail => true,
        Rule::Required => match value {
            V::Null => false,
            V::Str(s) => !s.iter().all(|c| matches!(c, b' ' | b'\t' | b'\n' | b'\r' | 0 | 0x0b)),
            V::Arr(a) => !a.is_empty(),
            _ => true,
        },
        Rule::String => matches!(value, V::Str(_)),
        Rule::Integer => match value {
            V::Int(_) => true,
            V::Str(s) => {
                let digits = s.strip_prefix(b"-").or_else(|| s.strip_prefix(b"+")).unwrap_or(s);
                !digits.is_empty()
                    && digits.iter().all(u8::is_ascii_digit)
                    && (&digits[..] == b"0" || digits[0] != b'0')
                    && std::str::from_utf8(digits).ok().and_then(|d| d.parse::<i64>().ok()).is_some()
            }
            _ => false,
        },
        Rule::Numeric => match value {
            V::Int(_) => true,
            V::Float(f) => f.is_finite(),
            V::Str(s) => numeric_str(s).is_some(),
            _ => false,
        },
        Rule::Boolean => match value {
            V::Bool(_) => true,
            V::Int(i) => *i == 0 || *i == 1,
            V::Str(s) => &s[..] == b"0" || &s[..] == b"1",
            _ => false,
        },
        Rule::Array => matches!(value, V::Arr(_)),
        Rule::Max(limit) => size(value, numeric_rules)? <= limit,
        Rule::Min(limit) => size(value, numeric_rules)? >= limit,
    })
}

fn size(value: &V, numeric_rules: bool) -> R<f64> {
    if numeric_rules {
        match value {
            V::Int(i) if i.unsigned_abs() < (1 << 53) => return Ok(*i as f64),
            V::Str(s) => match numeric_str(s) {
                Some(Num::I(i)) if i.unsigned_abs() < (1 << 53) => return Ok(i as f64),
                Some(_) => return fallback("size of a large or fractional number"),
                None => {}
            },
            V::Float(_) | V::Int(_) => return fallback("size of a large or fractional number"),
            _ => {}
        }
    }
    match value {
        V::Arr(a) => Ok(a.len() as f64),
        V::Str(s) => match std::str::from_utf8(s) {
            Ok(text) => Ok(text.chars().count() as f64),
            Err(_) => fallback("size of a string that is not UTF-8"),
        },
        V::Int(i) => Ok(i.to_string().len() as f64),
        V::Null => Ok(0.0),
        _ => fallback("size of a value of this type"),
    }
}
